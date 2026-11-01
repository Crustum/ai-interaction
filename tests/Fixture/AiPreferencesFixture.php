<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;
use Override;

/**
 * Participant preferences fixture.
 */
class AiPreferencesFixture extends TestFixture
{
    /**
     * Fixture table name.
     *
     * @var string
     */
    #[Override]
    public string $table = 'ai_preferences';

    /**
     * Fixture records.
     *
     * @var array<int, array<string, mixed>>
     */
    #[Override]
    public array $records = [];
}
