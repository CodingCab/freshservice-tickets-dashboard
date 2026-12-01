<?php

namespace Tests\Feature;

use App\Http\Controllers\TicketActionController;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RejectDraftTest extends TestCase
{
    private string $draftsDir;
    private string $tasksListPath;
    private string $processingListPath;
    private string $tasksRoot;
    private string $taskManagerStub;
    private string $taskManagerLog;
    private string $ticketId = '99001';

    protected function setUp(): void
    {
        parent::setUp();

        // Build an isolated tasks tree under sys_get_temp_dir().
        $this->tasksRoot = sys_get_temp_dir() . '/rejectdraft-' . uniqid();
        $this->draftsDir = $this->tasksRoot . '/tasks/drafts';
        mkdir($this->draftsDir, 0777, true);

        $this->tasksListPath = $this->tasksRoot . '/TICKETS-TASK-LIST.md';
        file_put_contents(
            $this->tasksListPath,
            "# Tickets Task List\n\n## Reply Drafting\n\n## Security Check\n\n- [ ] [[T{$this->ticketId}]](tasks/drafts/20260513-T{$this->ticketId}-fs-ticket.md) | **TICKET** stub\n\n## Ready to Send\n\n## Closed\n"
        );

        // The processing list the type handlers run on. Empty by default: the
        // ticket sits on the tickets list only.
        $this->processingListPath = $this->tasksRoot . '/TICKETS-PROCESSING-TASK-LIST.md';
        file_put_contents($this->processingListPath, $this->processingList(''));

        // Stub ticket file with the metadata lines the controller will mark stale.
        $ticketPath = $this->draftsDir . "/20260513-T{$this->ticketId}-fs-ticket.md";
        file_put_contents($ticketPath, $this->buildTicketFixture());

        // task-manager.py stub — a python script that records its argv to a
        // log file and exits 0. The controller invokes `python3 <stub>`, so
        // the stub must be valid python.
        $this->taskManagerLog = $this->tasksRoot . '/task-manager.log';
        $this->taskManagerStub = $this->tasksRoot . '/task-manager-stub.py';
        $logPathRepr = var_export($this->taskManagerLog, true);
        file_put_contents(
            $this->taskManagerStub,
            "import sys\nwith open(" . $logPathRepr . ", 'a') as fh:\n    for arg in sys.argv[1:]:\n        fh.write(arg + '\\n')\nsys.exit(0)\n"
        );
        chmod($this->taskManagerStub, 0644);

        // Wire env so the controller picks up our fixtures.
        putenv('TICKET_DRAFTS_DIR=' . $this->draftsDir);
        putenv('TICKETS_TASK_LIST_PATH=' . $this->tasksListPath);
        putenv('TICKETS_PROCESSING_TASK_LIST_PATH=' . $this->processingListPath);
        putenv('TASK_LISTS_ROOT=' . $this->tasksRoot);
        putenv('TASK_MANAGER_PATH=' . $this->taskManagerStub);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->tasksRoot);
        putenv('TICKET_DRAFTS_DIR');
        putenv('TICKETS_TASK_LIST_PATH');
        putenv('TICKETS_PROCESSING_TASK_LIST_PATH');
        putenv('TASK_LISTS_ROOT');
        putenv('TASK_MANAGER_PATH');
        parent::tearDown();
    }

    public function test_reject_draft_writes_feedback_marks_stale_and_moves(): void
    {
        $feedback = 'use Pan/Pani not ty';

        $response = $this->postJson(
            "/api/tickets/{$this->ticketId}/reject-draft",
            ['feedback' => $feedback]
        );

        $response->assertStatus(200);
        $response->assertJson([
            'status' => 'rejected',
            // The fixture records no verdict, so the draft goes to the orchestrator.
            'section' => 'Subtasking and Categorization',
            'feedback' => $feedback,
        ]);

        $ticketPath = $this->draftsDir . "/20260513-T{$this->ticketId}-fs-ticket.md";
        $contents = file_get_contents($ticketPath);

        // Drafter feedback line added with timestamp + verbatim text.
        $this->assertMatchesRegularExpression(
            '/\*\*Drafter Feedback:\*\*\s+\d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC — ' . preg_quote($feedback, '/') . '/',
            $contents
        );

        // Prior metadata marked stale (not removed).
        $this->assertStringContainsString(
            '**Reply Draft:** _(stale — superseded by Drafter Feedback)_',
            $contents
        );
        $this->assertStringContainsString(
            '**Security Check:** _(stale — superseded by Drafter Feedback)_',
            $contents
        );

        // Timeline entry appended with the originating section and the feedback.
        $this->assertMatchesRegularExpression(
            '/- \d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC: Draft rejected by reviewer \(from ## Security Check\)\. Feedback: '
                . preg_quote($feedback, '/') . '\. Moving back to Subtasking and Categorization\./',
            $contents
        );

        // task-manager.py move was invoked with the right args.
        $this->assertFileExists($this->taskManagerLog);
        $log = file_get_contents($this->taskManagerLog);
        $this->assertStringContainsString('move', $log);
        $this->assertStringContainsString('--task-file', $log);
        $this->assertStringContainsString("tasks/drafts/20260513-T{$this->ticketId}-fs-ticket.md", $log);
        $this->assertStringContainsString('--task-list-file', $log);
        $this->assertStringContainsString('tickets', $log);
        $this->assertStringContainsString('--section', $log);
        $this->assertSame([
            'move',
            '--task-file', "tasks/drafts/20260513-T{$this->ticketId}-fs-ticket.md",
            '--task-list-file', 'tickets',
            '--to-list', 'tickets-processing',
            '--section', 'Subtasking and Categorization',
        ], $this->taskManagerArgs());
        $this->assertStringNotContainsString('Reply Drafting', $log);
    }

    /**
     * A how-to ticket waiting in Human Review on the tickets list goes back to
     * the how-to type section on the processing list, where its handler
     * redrafts the reply with the reviewer's feedback.
     */
    public function test_reject_draft_on_how_to_ticket_moves_it_to_type_how_to_on_processing_list(): void
    {
        $this->writeTicket('How-to — export orders; answered (full)');
        file_put_contents($this->tasksListPath, $this->ticketsList('Human Review'));
        $feedback = 'use Pan/Pani not ty';

        $response = $this->postJson(
            "/api/tickets/{$this->ticketId}/reject-draft",
            ['feedback' => $feedback]
        );

        $response->assertStatus(200);
        $response->assertExactJson([
            'status' => 'rejected',
            'section' => 'Type - How-to',
            'feedback' => $feedback,
        ]);

        $this->assertSame([
            'move',
            '--task-file', "tasks/drafts/20260513-T{$this->ticketId}-fs-ticket.md",
            '--task-list-file', 'tickets',
            '--to-list', 'tickets-processing',
            '--section', 'Type - How-to',
        ], $this->taskManagerArgs());

        $contents = file_get_contents($this->ticketPath());
        $this->assertMatchesRegularExpression(
            '/- \d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC: Draft rejected by reviewer \(from ## Human Review\)\. Feedback: '
                . preg_quote($feedback, '/') . '\. Moving back to Type - How-to\.\n/',
            $contents
        );
        // The feedback the type handler reads, and the stale markers, are still written.
        $this->assertMatchesRegularExpression(
            '/\*\*Drafter Feedback:\*\*\s+\d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC — ' . preg_quote($feedback, '/') . '/',
            $contents
        );
        $this->assertStringContainsString('**Reply Draft:** _(stale — superseded by Drafter Feedback)_', $contents);
        // The verdict the route was read from is left untouched.
        $this->assertStringContainsString(
            'decomposition_verdict: "How-to — export orders; answered (full)"',
            $contents
        );
    }

    /**
     * A ticket already on the processing list is moved within that list:
     * no cross-list move, and the Timeline names the processing section it
     * came from.
     */
    public function test_reject_draft_on_processing_list_moves_within_it_without_to_list(): void
    {
        $this->writeTicket('Bug report — stock wrong after transfer; confirmed, B0101 filed');
        // While processing, the tickets list row is parked in Processing ticket.
        file_put_contents($this->tasksListPath, $this->ticketsList('Processing ticket'));
        file_put_contents($this->processingListPath, $this->processingList('Reply Security Check'));

        $response = $this->postJson(
            "/api/tickets/{$this->ticketId}/reject-draft",
            ['feedback' => 'name the transfer number']
        );

        $response->assertStatus(200);
        $response->assertJsonPath('section', 'Type - Bug report');
        $this->assertSame([
            'move',
            '--task-file', "tasks/drafts/20260513-T{$this->ticketId}-fs-ticket.md",
            '--task-list-file', 'tickets-processing',
            '--section', 'Type - Bug report',
        ], $this->taskManagerArgs());
        $this->assertNotContains('--to-list', $this->taskManagerArgs());

        $this->assertStringContainsString(
            'Draft rejected by reviewer (from ## Reply Security Check). Feedback: name the transfer number.'
                . ' Moving back to Type - Bug report.',
            file_get_contents($this->ticketPath())
        );
    }

    /**
     * The section an entry sits in on the processing list may be a `###`
     * type subsection; the Timeline names that subsection, not its parent.
     */
    public function test_reject_draft_records_the_type_subsection_it_came_from(): void
    {
        $this->writeTicket('Data lookup — sales for last week; answered');
        file_put_contents($this->tasksListPath, $this->ticketsList('Processing ticket'));
        file_put_contents($this->processingListPath, $this->processingList('Type - Data lookup'));

        $response = $this->postJson(
            "/api/tickets/{$this->ticketId}/reject-draft",
            ['feedback' => 'show the totals per store']
        );

        $response->assertStatus(200);
        $response->assertJsonPath('section', 'Type - Data lookup');
        $this->assertStringContainsString(
            'Draft rejected by reviewer (from ## Type - Data lookup).',
            file_get_contents($this->ticketPath())
        );
    }

    /**
     * A ticket written before the frontmatter move carries its verdict as a
     * `**Decomposition Verdict:**` body line; it routes the same way.
     */
    public function test_reject_draft_reads_the_legacy_body_verdict_line(): void
    {
        file_put_contents(
            $this->ticketPath(),
            str_replace(
                "**Security Check:** pass (no findings)\n",
                "**Security Check:** pass (no findings)\n**Decomposition Verdict:** Feature request — export button\n",
                $this->buildTicketFixture()
            )
        );

        $response = $this->postJson(
            "/api/tickets/{$this->ticketId}/reject-draft",
            ['feedback' => 'say when it ships']
        );

        $response->assertStatus(200);
        $response->assertJsonPath('section', 'Type - Feature request');
    }

    /**
     * When the move itself fails the reviewer is told; the response never
     * claims a section the ticket did not reach.
     */
    public function test_reject_draft_returns_500_when_the_move_fails(): void
    {
        $this->writeTicket('How-to — export orders; answered (full)');
        file_put_contents($this->taskManagerStub, "import sys\nsys.stderr.write('section not found')\nsys.exit(1)\n");

        $response = $this->postJson(
            "/api/tickets/{$this->ticketId}/reject-draft",
            ['feedback' => 'use Pan/Pani not ty']
        );

        $response->assertStatus(500);
        $this->assertNotSame('rejected', $response->json('status'));
    }

    #[DataProvider('reworkSections')]
    public function test_every_verdict_prefix_maps_to_its_type_section(string $verdict, string $section): void
    {
        $this->assertSame($section, TicketActionController::replyReworkSection($verdict));
    }

    /**
     * The table in reply-drafting-skill § "Where a draft is reworked".
     *
     * @return array<string, array{string, string}>
     */
    public static function reworkSections(): array
    {
        return [
            'how-to' => ['How-to — export orders; answered (full)', 'Type - How-to'],
            'data lookup' => ['Data lookup — sales last week', 'Type - Data lookup'],
            'bug report' => ['Bug report — stock wrong after transfer', 'Type - Bug report'],
            'third-party' => ['Third-party issue — courier API down', 'Type - Third-party issue'],
            'clover' => ['Clover issue — terminal offline', 'Type - Clover issues'],
            'multi-task' => ['Multi-task — 3 concerns (a, b, c)', 'Type - Multi-task tickets'],
            'ask requester' => ['Ask requester — which store', 'Type - Ask requester'],
            'feature request' => ['Feature request — export button', 'Type - Feature request'],
            'configuration' => ['Configuration change — add a printer', 'Type - Configuration change request'],
            'surrounding whitespace' => ["  How-to — trimmed\n", 'Type - How-to'],
            'decomposed (pre 2026-11-18)' => ['Decomposed — 2 subtasks', 'Subtasking and Categorization'],
            'human review' => ['Human Review — needs a decision', 'Subtasking and Categorization'],
            'empty' => ['', 'Subtasking and Categorization'],
            'prefix without the dash' => ['How-to questions', 'Subtasking and Categorization'],
            'lower case' => ['how-to — export', 'Subtasking and Categorization'],
        ];
    }

    public function test_reject_draft_404_when_ticket_file_missing(): void
    {
        $response = $this->postJson(
            '/api/tickets/77777/reject-draft',
            ['feedback' => 'something'] // 9 chars >= 5
        );
        $response->assertStatus(404);
        $response->assertJson(['error' => 'ticket_file_not_found']);
    }

    public function test_reject_draft_422_when_feedback_too_short(): void
    {
        $response = $this->postJson(
            "/api/tickets/{$this->ticketId}/reject-draft",
            ['feedback' => 'no']
        );
        $response->assertStatus(422);
        $response->assertJsonPath('error', 'validation_failed');
    }

    public function test_reject_draft_422_when_feedback_missing(): void
    {
        $response = $this->postJson(
            "/api/tickets/{$this->ticketId}/reject-draft",
            []
        );
        $response->assertStatus(422);
        $response->assertJsonPath('error', 'validation_failed');
    }

    public function test_reject_draft_422_when_feedback_too_long(): void
    {
        $response = $this->postJson(
            "/api/tickets/{$this->ticketId}/reject-draft",
            ['feedback' => str_repeat('a', 2001)]
        );
        $response->assertStatus(422);
        $response->assertJsonPath('error', 'validation_failed');
    }

    /**
     * Rejecting is not gated by section: a reviewer saying "this draft is
     * wrong, write another" is a decision the pipeline position never overrides.
     * The section the ticket came from is recorded in the Timeline instead.
     */
    public function test_reject_draft_allowed_from_any_section(): void
    {
        // Move the entry to a section that holds no draft at all.
        file_put_contents(
            $this->tasksListPath,
            "# Tickets Task List\n\n## New\n\n- [ ] [[T{$this->ticketId}]](tasks/drafts/20260513-T{$this->ticketId}-fs-ticket.md) | **TICKET** stub\n\n## Reply Drafting\n\n## Closed\n"
        );

        $response = $this->postJson(
            "/api/tickets/{$this->ticketId}/reject-draft",
            ['feedback' => 'this is some feedback']
        );
        $response->assertStatus(200);
        $response->assertJsonPath('status', 'rejected');
        $response->assertJsonPath('section', 'Subtasking and Categorization');

        $contents = file_get_contents($this->draftsDir . "/20260513-T{$this->ticketId}-fs-ticket.md");
        $this->assertStringContainsString(
            'Draft rejected by reviewer (from ## New).',
            $contents
        );
    }

    public function test_reject_draft_truncates_long_feedback_in_timeline(): void
    {
        $longFeedback = str_repeat('x', 150);
        $response = $this->postJson(
            "/api/tickets/{$this->ticketId}/reject-draft",
            ['feedback' => $longFeedback]
        );
        $response->assertStatus(200);

        $ticketPath = $this->draftsDir . "/20260513-T{$this->ticketId}-fs-ticket.md";
        $contents = file_get_contents($ticketPath);
        // Timeline should contain the truncated form ending in `...`
        $this->assertMatchesRegularExpression(
            '/Feedback: x{100}\.\.\./',
            $contents
        );
    }

    private function ticketPath(): string
    {
        return $this->draftsDir . "/20260513-T{$this->ticketId}-fs-ticket.md";
    }

    /** The ticket fixture with its verdict in the YAML frontmatter, as the pipeline writes it. */
    private function writeTicket(string $verdict): void
    {
        $frontmatter = "---\n"
            . "id: T{$this->ticketId}\n"
            . "labels: TICKET\n"
            . "home: TICKETS-TASK-LIST\n"
            . 'decomposition_verdict: ' . json_encode($verdict, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
            . "multi_task: no\n"
            . "---\n\n";
        file_put_contents($this->ticketPath(), $frontmatter . $this->buildTicketFixture());
    }

    private function entry(): string
    {
        return "- [ ] [[T{$this->ticketId}]](tasks/drafts/20260513-T{$this->ticketId}-fs-ticket.md) | **TICKET** stub\n\n";
    }

    private function ticketsList(string $section): string
    {
        $out = "# Tickets Task List\n\n";
        foreach (['New', 'Processing ticket', 'Human Review', 'Closed'] as $s) {
            $out .= "## {$s}\n\n" . ($s === $section ? $this->entry() : '');
        }
        return $out;
    }

    /** The processing list's shape: type handlers are `###` subsections. */
    private function processingList(string $section): string
    {
        $out = "# Tickets Processing Task List\n\n";
        $headings = [
            '## New', '## Subtasking and Categorization', '### Type - How-to',
            '### Type - Data lookup', '### Type - Bug report', '## Reply Security Check', '## Done',
        ];
        foreach ($headings as $heading) {
            $name = ltrim($heading, '# ');
            $out .= "{$heading}\n\n" . ($name === $section ? $this->entry() : '');
        }
        return $out;
    }

    /** @return list<string> the argv of every task-manager.py call, in order. */
    private function taskManagerArgs(): array
    {
        if (!is_file($this->taskManagerLog)) {
            return [];
        }
        return array_values(array_filter(
            explode("\n", file_get_contents($this->taskManagerLog)),
            fn (string $l) => $l !== ''
        ));
    }

    private function buildTicketFixture(): string
    {
        return <<<MD
# Ticket T{$this->ticketId}

**Subject:** Test ticket
**Requester:** Test User <user@example.com>
**Reply Draft:** [./20260513-T{$this->ticketId}-reply-draft.md](./20260513-T{$this->ticketId}-reply-draft.md)
**Security Check:** pass (no findings)

## Subject

Test subject

## Body

Test body

## Replies

_(none)_

## Subtasks

_(none)_

## Timeline

- 2026-05-13 09:00 UTC: Created.

MD;
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
