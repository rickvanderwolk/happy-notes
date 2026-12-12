<?php

namespace App\Console\Commands;

use App\Models\CspReport;
use Illuminate\Console\Command;

final class CspReports extends Command
{
    protected $signature = 'csp:reports {--clear : Delete all stored reports}';

    protected $description = 'List the Content Security Policy violations browsers reported';

    public function handle(): int
    {
        if ($this->option('clear')) {
            $deleted = CspReport::query()->delete();
            $this->info("Deleted {$deleted} reports.");

            return self::SUCCESS;
        }

        $reports = CspReport::query()->orderByDesc('count')->orderByDesc('updated_at')->get();

        if ($reports->isEmpty()) {
            $this->info('No CSP violations reported.');

            return self::SUCCESS;
        }

        $this->table(
            ['Count', 'Directive', 'Blocked', 'Page', 'Source', 'Sample', 'First seen', 'Last seen'],
            $reports->map(fn (CspReport $report) => [
                $report->count,
                $report->directive,
                $report->blocked_uri,
                $report->document_path,
                $report->source_file !== null ? $report->source_file . ($report->line !== null ? ":{$report->line}" : '') : '',
                $report->sample ?? '',
                $report->created_at?->toDateTimeString() ?? '',
                $report->updated_at?->toDateTimeString() ?? '',
            ])->all()
        );

        return self::SUCCESS;
    }
}
