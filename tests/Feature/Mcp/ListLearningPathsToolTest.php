<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\ContentServer;
use App\Mcp\Tools\ListLearningPathsTool;
use App\Models\LearningPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ListLearningPathsToolTest extends TestCase
{
    use RefreshDatabase;

    public static function bulgarianSpellings(): array
    {
        return [['bg'], ['BG'], ['Bulgarian'], ['bulgarian']];
    }

    // Paths store the language as 'BG', but a client following the schema may
    // name it in full or in any case; each spelling finds the same paths.
    #[DataProvider('bulgarianSpellings')]
    public function test_the_language_filter_matches_code_or_name_ignoring_case(string $language): void
    {
        LearningPath::create(['name' => 'Bulgarian Basics', 'language' => 'BG']);

        ContentServer::tool(ListLearningPathsTool::class, ['language' => $language])
            ->assertOk()
            ->assertSee('Bulgarian Basics');
    }

    public function test_the_language_filter_leaves_out_other_languages(): void
    {
        LearningPath::create(['name' => 'Bulgarian Basics', 'language' => 'BG']);

        ContentServer::tool(ListLearningPathsTool::class, ['language' => 'English'])
            ->assertOk()
            ->assertDontSee('Bulgarian Basics');
    }
}
