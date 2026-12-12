<?php

namespace App\Http\Controllers;

use App\Models\CspReport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class CspReportController extends Controller
{
    private const MAX_BODY_BYTES = 16384;

    public function __invoke(Request $request): Response
    {
        $body = $request->getContent();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return response()->noContent();
        }

        $data = json_decode($body, true);
        $report = is_array($data) ? ($data['csp-report'] ?? null) : null;
        if (!is_array($report)) {
            return response()->noContent();
        }

        $fields = [
            'directive' => $this->directive($report),
            'blocked_uri' => $this->limit($this->text($report['blocked-uri'] ?? null) ?? '', 255),
            'document_path' => $this->documentPath($this->text($report['document-uri'] ?? null)),
            'source_file' => $this->withoutQuery($this->text($report['source-file'] ?? null)),
            'line' => is_int($report['line-number'] ?? null) ? $report['line-number'] : null,
            'sample' => $this->text($report['script-sample'] ?? null),
        ];

        if ($fields['directive'] === '') {
            return response()->noContent();
        }

        $hash = hash('sha256', implode("\n", array_map(fn ($value) => (string) $value, $fields)));
        $existing = CspReport::query()->where('hash', $hash)->first();

        if ($existing) {
            $existing->count++;
            $existing->save();
        } elseif (CspReport::query()->count() < CspReport::MAX_ROWS) {
            $new = new CspReport();
            $new->hash = $hash;
            $new->directive = $fields['directive'];
            $new->blocked_uri = $fields['blocked_uri'];
            $new->document_path = $fields['document_path'];
            $new->source_file = $fields['source_file'];
            $new->line = $fields['line'];
            $new->sample = $fields['sample'];
            $new->save();
        }

        return response()->noContent();
    }

    /**
     * @param array<mixed> $report
     */
    private function directive(array $report): string
    {
        $directive = $this->text($report['effective-directive'] ?? null)
            ?? $this->text($report['violated-directive'] ?? null)
            ?? '';

        return $this->limit(strtok($directive, ' ') ?: '', 64);
    }

    private function documentPath(?string $uri): string
    {
        $path = $uri !== null ? (parse_url($uri, PHP_URL_PATH) ?? '') : '';
        $path = (string) preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '{uuid}', (string) $path);

        return $this->limit($path, 255);
    }

    private function withoutQuery(?string $uri): ?string
    {
        if ($uri === null) {
            return null;
        }

        return $this->limit((string) strtok($uri, '?#'), 255);
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $this->limit($value, 255) : null;
    }

    private function limit(string $value, int $length): string
    {
        return mb_substr($value, 0, $length);
    }
}
