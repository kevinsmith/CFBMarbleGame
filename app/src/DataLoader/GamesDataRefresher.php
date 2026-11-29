<?php

declare(strict_types=1);

namespace App\DataLoader;

use App\DateFormat;
use App\Rankings\Games\Winner;
use App\Rankings\Teams\Conference;
use App\Rankings\Teams\Subdivision;
use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use PDO;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

use function count;
use function in_array;
use function json_decode;
use function str_contains;

use const JSON_THROW_ON_ERROR;

/**
 * @phpstan-type CfbdApiGamesResponse array<array{
 *     id: int,
 *     season: int,
 *     week: int,
 *     seasonType: string,
 *     startDate: string,
 *     startTimeTBD: bool,
 *     completed: bool,
 *     neutralSite: bool,
 *     conferenceGame: bool,
 *     attendance: ?int,
 *     venueId: int,
 *     venue: string,
 *     homeId: int,
 *     homeTeam: string,
 *     homeClassification: string,
 *     homeConference: string,
 *     homePoints: int,
 *     homeLineScores: array<int, int>,
 *     homePostgameWinProbability: float,
 *     homePregameElo: ?int,
 *     homePostgameElo: ?int,
 *     awayId: int,
 *     awayTeam: string,
 *     awayClassification: string,
 *     awayConference: string,
 *     awayPoints: int,
 *     awayLineScores: array<int, int>,
 *     awayPostgameWinProbability: float,
 *     awayPregameElo: ?int,
 *     awayPostgameElo: ?int,
 *     excitementIndex: float,
 *     highlights: string,
 *     notes: ?string
 * }>
 * @phpstan-type TeamArray array{
 *     name: string,
 *     subdivision: Subdivision,
 *     conference: Conference
 * }
 * @phpstan-type GameArray array{
 *     date: DateTimeImmutable,
 *     week_number: int,
 *     neutral_site: int,
 *     conference_championship: int,
 *     completed: bool,
 *     home_team_cfbd_id: int,
 *     away_team_cfbd_id: int,
 *     home_team_points: ?int,
 *     away_team_points: ?int
 * }
 */
final readonly class GamesDataRefresher
{
    public function __construct(
        private Client $cfbdApiClient,
        private PDO $pdo,
        private LoggerInterface $logger,
    ) {
    }

    public function pullAndStoreFreshData(int $year): void
    {
        $this->logger->notice('Starting data refresh from the CollegeFootballData.com API...');

        $data = $this->fetchFromCfbdApi($year);
        $this->logger->notice('Successfully fetched data');

        [$games, $teams] = $this->extractGamesAndTeams($data);
        $this->logger->notice('Extracted ' . count($teams) . ' teams and ' . count($games) . ' games');

        $this->saveTeams($teams);

        $games = $this->applyDataCorrectionsToGames($games);

        $this->saveGames($games, $year);

        $this->logger->notice('Data refresh completed successfully');
    }

    /** @return CfbdApiGamesResponse */
    private function fetchFromCfbdApi(int $year): array
    {
        $apiResponse = $this->cfbdApiClient->get(
            '/games',
            [
                RequestOptions::QUERY => [
                    'year' => (string) $year,
                    'classification' => 'fbs',
                    'seasonType' => 'regular',
                ],
            ],
        )->getBody()->getContents();

        /** @var CfbdApiGamesResponse $data */
        $data = json_decode($apiResponse, true, flags: JSON_THROW_ON_ERROR);

        return $data;
    }

    /**
     * @param CfbdApiGamesResponse $data
     *
     * @return array{0: GameArray[], 1: TeamArray[]}
     */
    private function extractGamesAndTeams(array $data): array
    {
        $games = [];
        $teams = [];

        foreach ($data as $game) {
            $gameId = (int) $game['id'];

            $gameDate = DateTimeImmutable::createFromFormat(DateFormat::CFBDAPI, $game['startDate']);
            if ($gameDate === false) {
                throw new RuntimeException('Failed to parse game date: ' . $game['startDate']);
            }

            $games[$gameId] = [
                'date' => $gameDate,
                'week_number' => (int) $game['week'],
                'neutral_site' => (int) $game['neutralSite'],
                // CFBD names each conference championship game in the notes, such as "Edward Jones Big 12 Championship".
                'conference_championship' => (int) str_contains($game['notes'] ?? '', 'Championship'),
                'completed' => $game['completed'],
                'home_team_cfbd_id' => (int) $game['homeId'],
                'away_team_cfbd_id' => (int) $game['awayId'],
                'home_team_points' => $game['homePoints'],
                'away_team_points' => $game['awayPoints'],
            ];

            $homeId = (int) $game['homeId'];

            $teams[$homeId] = [
                'name' => $game['homeTeam'],
                'subdivision' => Subdivision::fromString($game['homeClassification']),
                'conference' => Conference::fromString($game['homeConference']),
            ];

            $awayId = (int) $game['awayId'];

            $teams[$awayId] = [
                'name' => $game['awayTeam'],
                'subdivision' => Subdivision::fromString($game['awayClassification']),
                'conference' => Conference::fromString($game['awayConference']),
            ];
        }

        return [$games, $teams];
    }

    /** @param TeamArray[] $teams */
    private function saveTeams(array $teams): void
    {
        try {
            $this->pdo->beginTransaction();

            $stmt = $this->pdo->prepare(<<<'SQL'
            INSERT INTO teams (name, subdivision, conference, cfbd_id)
                VALUES (:name, :subdivision, :conference, :cfbd_id)
            ON CONFLICT(cfbd_id) DO UPDATE SET
                name = :name,
                subdivision = :subdivision,
                conference = :conference;
            SQL);

            foreach ($teams as $cfbdId => $team) {
                $stmt->execute([
                    'name' => $team['name'],
                    'subdivision' => $team['subdivision']->name,
                    'conference' => $team['conference']->value,
                    'cfbd_id' => $cfbdId,
                ]);
            }

            $this->pdo->commit();

            $this->logger->notice('Inserted or updated ' . count($teams) . ' teams successfully');
        } catch (Throwable $e) {
            $this->pdo->rollback();

            throw $e;
        }
    }

    /** @return array<int, int> mapping of CFBD ID to internal team ID */
    private function getTeamIdMapping(): array
    {
        $stmt = $this->pdo->prepare('SELECT id, cfbd_id FROM teams');
        $stmt->execute();

        $mapping = [];

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            /** @var array{cfbd_id: int, id: int} $row */
            $mapping[(int) $row['cfbd_id']] = (int) $row['id'];
        }

        return $mapping;
    }

    /**
     * @param GameArray[] $games
     *
     * @return GameArray[]
     */
    private function applyDataCorrectionsToGames(array $games): array
    {
        foreach ($games as $cfbdId => $game) {
            // Sam Houston home games are hosted at Shell Energy Stadium for 2025. These are not neutral site games.
            if (in_array($cfbdId, [401757224, 401757279, 401757284, 401757300, 401757311], true)) {
                $games[$cfbdId]['neutral_site'] = 0;
            }
        }

        return $games;
    }

    /** @param GameArray[] $games */
    private function saveGames(array $games, int $year): void
    {
        $teamIdMapping = $this->getTeamIdMapping();

        try {
            $this->pdo->beginTransaction();

            $stmt = $this->pdo->prepare(<<<'SQL'
            INSERT INTO games (date, week_number, season, neutral_site, conference_championship, home_team_id, away_team_id, winner, cfbd_id)
                VALUES (:date, :week_number, :season, :neutral_site, :conference_championship, :home_team_id, :away_team_id, :winner, :cfbd_id)
            ON CONFLICT(cfbd_id) DO UPDATE SET
                date = :date,
                week_number = :week_number,
                season = :season,
                neutral_site = :neutral_site,
                conference_championship = :conference_championship,
                home_team_id = :home_team_id,
                away_team_id = :away_team_id,
                winner = :winner,
                cfbd_id = :cfbd_id;
            SQL);

            foreach ($games as $cfbdId => $game) {
                $homeTeamId = $teamIdMapping[$game['home_team_cfbd_id']] ?? null;
                $awayTeamId = $teamIdMapping[$game['away_team_cfbd_id']] ?? null;

                if ($homeTeamId === null) {
                    throw new RuntimeException('Home team with CFBD ID ' . $game['home_team_cfbd_id'] . ' not found in teams table for game ' . $cfbdId);
                }

                if ($awayTeamId === null) {
                    throw new RuntimeException('Away team with CFBD ID ' . $game['away_team_cfbd_id'] . ' not found in teams table for game ' . $cfbdId);
                }

                $stmt->execute([
                    'date' => $game['date']->format(DateFormat::SQLITE),
                    'week_number' => $game['week_number'],
                    'season' => $year,
                    'neutral_site' => $game['neutral_site'],
                    'conference_championship' => $game['conference_championship'],
                    'home_team_id' => $homeTeamId,
                    'away_team_id' => $awayTeamId,
                    'winner' => $this->determineWinner($game)?->value,
                    'cfbd_id' => $cfbdId,
                ]);
            }

            $this->pdo->commit();

            $this->logger->notice('Inserted or updated ' . count($games) . ' games successfully');
        } catch (Throwable $e) {
            $this->pdo->rollback();

            throw $e;
        }
    }

    /** @param GameArray $game */
    private function determineWinner(array $game): Winner|null
    {
        if (! $game['completed'] || $game['home_team_points'] === null || $game['away_team_points'] === null) {
            return null;
        }

        if ($game['home_team_points'] > $game['away_team_points']) {
            return Winner::Home;
        }

        if ($game['home_team_points'] < $game['away_team_points']) {
            return Winner::Away;
        }

        $this->logger->error(
            'Home and away team points are equal for the week ' . $game['week_number'] . ' game between ' .
            $game['home_team_cfbd_id'] . ' and ' . $game['away_team_cfbd_id'] . '. Not declaring a winner yet.',
        );

        return null;
    }
}
