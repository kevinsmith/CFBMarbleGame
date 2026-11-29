<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddConferenceChampionshipToGames extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
        ALTER TABLE games ADD COLUMN conference_championship INTEGER NOT NULL DEFAULT 0;
        SQL);

        // In 2025, week 15 contains only the conference championship games. The data refresh sets the flag for other seasons.
        $this->execute(<<<'SQL'
        UPDATE games SET conference_championship = 1 WHERE season = 2025 AND week_number = 15;
        SQL);
    }

    public function down(): void
    {
        $this->execute(<<<'SQL'
        ALTER TABLE games DROP COLUMN conference_championship;
        SQL);
    }
}
