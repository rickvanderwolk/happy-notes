<?php

namespace Tests\Feature;

use App\Models\CspReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class CspReportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param array<string, mixed> $report
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function sendReport(array $report): TestResponse
    {
        return $this->call(
            'POST',
            '/api/csp-report',
            server: ['CONTENT_TYPE' => 'application/csp-report'],
            content: (string) json_encode(['csp-report' => $report])
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        return [
            'document-uri' => 'https://happynotes.cc/notes/9b2f6a3e-1c4d-4e5f-8a7b-0c1d2e3f4a5b?q=secret',
            'violated-directive' => 'script-src-elem',
            'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'inline',
            'source-file' => 'https://happynotes.cc/build/assets/app.js?v=1',
            'line-number' => 12,
            'script-sample' => 'alert(1)',
        ];
    }

    public function test_the_policy_points_browsers_to_the_report_endpoint(): void
    {
        $user = User::factory()->create();

        $csp = (string) $this->actingAs($user)->get('/notes')->headers->get('Content-Security-Policy-Report-Only');

        $this->assertStringContainsString('report-uri /api/csp-report', $csp);
    }

    public function test_a_report_is_stored_without_query_strings_or_note_ids(): void
    {
        $this->sendReport($this->report())->assertNoContent();

        $report = CspReport::query()->sole();
        $this->assertSame('script-src-elem', $report->directive);
        $this->assertSame('inline', $report->blocked_uri);
        $this->assertSame('/notes/{uuid}', $report->document_path);
        $this->assertSame('https://happynotes.cc/build/assets/app.js', $report->source_file);
        $this->assertSame(12, $report->line);
        $this->assertSame('alert(1)', $report->sample);
        $this->assertSame(1, $report->count);
    }

    public function test_the_same_violation_is_counted_instead_of_stored_again(): void
    {
        $this->sendReport($this->report());
        $other = $this->report();
        $other['document-uri'] = 'https://happynotes.cc/notes/0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
        $this->sendReport($other);

        $this->assertSame(2, CspReport::query()->sole()->count);
    }

    public function test_the_older_violated_directive_is_used_when_the_effective_one_is_missing(): void
    {
        $report = $this->report();
        unset($report['effective-directive']);
        $report['violated-directive'] = "img-src 'self' data:";

        $this->sendReport($report);

        $this->assertSame('img-src', CspReport::query()->sole()->directive);
    }

    public function test_bodies_that_are_not_a_report_are_ignored(): void
    {
        $this->call('POST', '/api/csp-report', content: 'not json')->assertNoContent();
        $this->call('POST', '/api/csp-report', content: '{"foo":"bar"}')->assertNoContent();
        $this->sendReport(['blocked-uri' => 'inline'])->assertNoContent();
        $this->call('POST', '/api/csp-report', content: (string) json_encode([
            'csp-report' => $this->report() + ['padding' => str_repeat('x', 20000)],
        ]))->assertNoContent();

        $this->assertSame(0, CspReport::query()->count());
    }

    public function test_new_violations_stop_being_stored_at_the_row_limit(): void
    {
        $now = now();
        CspReport::query()->insert(array_map(fn (int $i) => [
            'hash' => hash('sha256', (string) $i),
            'directive' => 'img-src',
            'blocked_uri' => "https://example.com/{$i}.png",
            'document_path' => '/notes',
            'created_at' => $now,
            'updated_at' => $now,
        ], range(1, CspReport::MAX_ROWS)));

        $this->sendReport($this->report())->assertNoContent();

        $this->assertSame(CspReport::MAX_ROWS, CspReport::query()->count());
    }

    public function test_the_command_lists_the_reports_and_clears_them(): void
    {
        $this->sendReport($this->report());

        $this->artisan('csp:reports')->expectsOutputToContain('script-src-elem')->assertSuccessful();
        $this->artisan('csp:reports --clear')->expectsOutput('Deleted 1 reports.')->assertSuccessful();
        $this->artisan('csp:reports')->expectsOutput('No CSP violations reported.')->assertSuccessful();
    }
}
