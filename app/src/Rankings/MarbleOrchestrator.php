<?php

declare(strict_types=1);

namespace App\Rankings;

use App\Rankings\Games\Game;
use App\Rankings\Games\Winner;
use App\Rankings\Teams\Conference;
use App\Rankings\Teams\Subdivision;
use App\Rankings\Teams\Team;
use LogicException;
use Psr\Log\LoggerInterface;

use function array_filter;
use function array_merge;
use function array_values;
use function in_array;
use function ksort;
use function round;
use function uasort;

final readonly class MarbleOrchestrator
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    /**
     * @param Team[] $teams
     * @param Game[] $games
     *
     * @return Team[]
     */
    public function getRankedTeams(int $week, array $teams, array $games): array
    {
        foreach ($teams as $team) {
            // The team repository can give the same Team objects again. Counts from an earlier pass would be doubled.
            if ($team->getMarbles() !== 0 || $team->getWins() !== 0 || $team->getLosses() !== 0) {
                throw new LogicException('Team ' . $team->teamName . ' has counts from an earlier pass. Rank each set of teams one time only.');
            }

            $this->doleOutInitialMarbles($team, $games);
        }

        foreach ($this->gamesUntilWeek($week, $games) as $game) {
            $this->awardMarbles($game);
        }

        return $this->rankTeamsWithMarbles($teams);
    }

    /**
     * Rank the teams for the week and for the previous week in one pass over the games.
     *
     * @param Team[] $teams
     * @param Game[] $games
     *
     * @return array{0: Team[], 1: array<int, int>} The ranked teams, and the previous rank of each team by team id.
     */
    public function getRankedTeamsWithPreviousRanks(int $week, array $teams, array $games): array
    {
        if ($week <= 1) {
            return [$this->getRankedTeams($week, $teams, $games), []];
        }

        $previousRanks = [];

        foreach ($this->getRankedTeams($week - 1, $teams, $games) as $team) {
            $previousRanks[$team->id->id] = $team->getMarbleRank();
        }

        foreach ($this->gamesInWeek($week - 1, $games) as $game) {
            $this->awardMarbles($game);
        }

        return [$this->rankTeamsWithMarbles($teams), $previousRanks];
    }

    /** @param Game[] $games */
    public function determineMostRecentContiguousCompleteWeek(array $games): int
    {
        $gamesByWeek = [];

        foreach ($games as $game) {
            $gamesByWeek[$game->weekNumber][] = $game;
        }

        ksort($gamesByWeek);

        $mostRecentCompleteWeek = 0;

        foreach ($gamesByWeek as $week => $gamesForTheWeek) {
            if (! $this->isWeekComplete($gamesForTheWeek)) {
                break;
            }

            $mostRecentCompleteWeek = $week;
        }

        return $mostRecentCompleteWeek;
    }

    /** @param Game[] $games */
    private function doleOutInitialMarbles(Team $team, array $games): void
    {
        if ($team->subdivision !== Subdivision::FBS) {
            return;
        }

        $initialMarbles = 100;

        $powerConferences = [
            Conference::BigTen,
            Conference::Big12,
            Conference::ACC,
            Conference::SEC,
        ];

        // Filter out conference championships
        $games = array_filter($games, static function (Game $game): bool {
            return ! $game->conferenceChampionship;
        });

        foreach ($this->getOpponents($team, $games) as $opponent) {
            // Add 10 marbles if opponent is a power conference team
            if (in_array($opponent->conference, $powerConferences, true)) {
                $initialMarbles += 10;
            }

            // Add 10 marbles if the opponent is Notre Dame
            if ($opponent->teamName === 'Notre Dame') {
                $initialMarbles += 10;
            }
        }

        $team->receiveMarbles($initialMarbles);
    }

    /**
     * @param Game[] $games
     *
     * @return Team[]
     */
    private function getOpponents(Team $team, array $games): array
    {
        $opponents = [];

        foreach ($games as $game) {
            // phpcs:ignore SlevomatCodingStandard.Operators.DisallowEqualOperators.DisallowedEqualOperator
            if ($game->homeTeam == $team) {
                $opponents[] = $game->awayTeam;
            }

            // phpcs:ignore SlevomatCodingStandard.Operators.DisallowEqualOperators.DisallowedEqualOperator
            if ($game->awayTeam == $team) {
                $opponents[] = $game->homeTeam;
            }
        }

        return $opponents;
    }

    /**
     * @param Team[] $teams
     *
     * @return Team[]
     */
    private function rankTeamsWithMarbles(array $teams): array
    {
        return $this->applyStandardCompetitionRanking($this->removeTeamsWithoutMarbles($teams));
    }

    /**
     * @param Team[] $teams
     *
     * @return Team[]
     */
    private function removeTeamsWithoutMarbles(array $teams): array
    {
        return array_values(
            array_filter(
                $teams,
                static function (Team $team): bool {
                    return $team->getMarbles() > 0;
                },
            ),
        );
    }

    /**
     * @param Game[] $games
     *
     * @return Game[]
     */
    private function gamesUntilWeek(int $week, array $games): array
    {
        $gamesByWeek = [];

        foreach ($games as $game) {
            if ($game->weekNumber < $week) {
                $gamesByWeek[$game->weekNumber][] = $game;
            }
        }

        ksort($gamesByWeek);

        return array_merge(...$gamesByWeek);
    }

    /**
     * @param Game[] $games
     *
     * @return Game[]
     */
    private function gamesInWeek(int $week, array $games): array
    {
        return array_values(
            array_filter($games, static fn (Game $game): bool => $game->weekNumber === $week),
        );
    }

    /** @param Game[] $gamesForTheWeek */
    private function isWeekComplete(array $gamesForTheWeek): bool
    {
        foreach ($gamesForTheWeek as $game) {
            if ($game->winner === null) {
                return false;
            }
        }

        return true;
    }

    private function awardMarbles(Game $game): void
    {
        $loggerContext = [
            'game' => [
                'id' => $game->id->id,
                'date' => $game->date->format('Y-m-d'),
                'week' => $game->weekNumber,
                'neutral_site' => $game->neutralSite,
                'winner' => $game->winner?->value,
            ],
        ];

        $winner = $game->winningTeam();
        $loser = $game->losingTeam();

        // Record the result before the FCS check below. A win against an FCS team moves no marbles, but it is a win.
        $winner->recordWin();
        $loser->recordLoss();

        $loggerContext['winner'] = [
            'id' => $winner->id->id,
            'team' => $winner->teamName,
            'subdivision' => $winner->subdivision->name,
            'conference' => $winner->conference->value,
            'marbles_before_game' => $winner->getMarbles(),
        ];
        $loggerContext['loser'] = [
            'id' => $loser->id->id,
            'team' => $loser->teamName,
            'subdivision' => $loser->subdivision->name,
            'conference' => $loser->conference->value,
            'marbles_before_game' => $loser->getMarbles(),
        ];

        if ($loser->subdivision === Subdivision::FCS) {
            // This also means that games involving 2 FCS teams with marbles won't award
            // marbles to the winner. Bug in the algorithm?
            $this->logger->debug('Loser was FCS. No marbles to move.', $loggerContext);

            return;
        }

        $winPercentage = $this->determineWinPercentage($game);

        $loggerContext['win_percentage'] = $winPercentage * 100 . '%';

        $marblesToMove = (int) round($loser->getMarbles() * $winPercentage);

        $loser->giveUpMarbles($marblesToMove);
        $winner->receiveMarbles($marblesToMove);

        $loggerContext['marbles_awarded'] = $marblesToMove;
        $loggerContext['winner']['marbles_after_game'] = $winner->getMarbles();
        $loggerContext['loser']['marbles_after_game'] = $loser->getMarbles();

        $this->logger->debug('Marbles awarded.', $loggerContext);
    }

    private function determineWinPercentage(Game $game): float
    {
        if ($game->winningTeam()->subdivision === Subdivision::FCS) {
            return 0.25;
        }

        // Rule 2 scores a conference championship as a neutral site game, also when a team plays it at home.
        if ($game->neutralSite || $game->conferenceChampionship) {
            return 0.2;
        }

        if ($game->winner === Winner::Away) {
            return 0.25;
        }

        return 0.2;
    }

    /**
     * @param Team[] $teams
     *
     * @return Team[]
     */
    private function applyStandardCompetitionRanking(array $teams): array
    {
        $teams = $this->sortByMarblesDescendingThenAlphabetically($teams);

        $rankedTeams = [];
        $currentRank = 1;
        $previousMarbles = null;
        $teamsAtCurrentMarbleCount = 0;

        foreach ($teams as $team) {
            if ($previousMarbles !== null && $team->getMarbles() < $previousMarbles) {
                $currentRank += $teamsAtCurrentMarbleCount;
                $teamsAtCurrentMarbleCount = 0;
            }

            $teamsAtCurrentMarbleCount++;
            $previousMarbles = $team->getMarbles();
            $team->setMarbleRank($currentRank);

            $rankedTeams[] = $team;
        }

        return $rankedTeams;
    }

    /**
     * @param Team[] $teams
     *
     * @return Team[]
     */
    private function sortByMarblesDescendingThenAlphabetically(array $teams): array
    {
        uasort($teams, static function (Team $a, Team $b): int {
            $marbleComparison = $b->getMarbles() <=> $a->getMarbles();

            return $marbleComparison !== 0 ? $marbleComparison : $a->teamName <=> $b->teamName;
        });

        return $teams;
    }
}
