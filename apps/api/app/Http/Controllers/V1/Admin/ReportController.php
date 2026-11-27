<?php

namespace App\Http\Controllers\V1\Admin;

use App\Domain\Admin\Csv;
use App\Domain\Admin\PdfWriter;
use App\Domain\Admin\ReportBuilder;
use App\Domain\Admin\ReportCatalog;
use App\Http\Controllers\Controller;
use App\Models\ExportJob;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Reports and exports (specification section 16). The screen, CSV and PDF are all produced by the same
 * authorization-scoped ReportBuilder; exports are recorded, expire and are audited with their row count
 * and filters. There are deliberately no sales, revenue, margin or profitability reports.
 */
class ReportController extends Controller
{
    public function index(): JsonResponse
    {
        Authz::require('report.read');

        return response()->json(['items' => ReportCatalog::visible()]);
    }

    public function show(Request $request, string $key): JsonResponse
    {
        Authz::require('report.read');
        $report = ReportBuilder::build($key, $request->query());

        if (isset(ReportCatalog::find($key)['requires'])) {
            // Reading a restricted report (payroll register) is a sensitive read: access is logged.
            Audit::log('report.read', 'Report', $key, [
                'after' => ['rows' => count($report['rows']), 'filters' => $this->appliedFilters($request->query())],
            ]);
        }

        return response()->json($report);
    }

    /** POST /reports/exports {key, filters, format: "CSV"|"PDF"} */
    public function export(Request $request): JsonResponse
    {
        Authz::require('report.read');
        $data = Api::input($request, [
            'key' => 'nullable|string|max:64',
            'filters' => 'nullable|array',
            'format' => 'nullable|string|max:8',
        ]);
        $key = (string) ($data['key'] ?? '');
        $input = $data['filters'] ?? [];
        $format = ($data['format'] ?? null) === 'PDF' ? 'PDF' : 'CSV';

        // Same scoped report builder for both formats, so an export can't reveal more than the screen.
        $report = ReportBuilder::build($key, $input);
        $filters = $this->appliedFilters($input);
        $now = now()->utc()->startOfSecond();
        $expiresAt = $now->copy()->addHours((int) config('portal.exports.ttl_hours', 24));
        $filename = $key.'-'.$now->format('YmdHi').'.'.strtolower($format);

        $job = DB::transaction(function () use ($key, $format, $filters, $report, $filename, $expiresAt): ExportJob {
            $job = ExportJob::query()->create([
                'kind' => 'report',
                'key' => $key,
                'format' => $format,
                'requested_by' => Ctx::userId(),
                'filters' => $filters,
                'row_count' => count($report['rows']),
                'filename' => $filename,
                'expires_at' => $expiresAt,
            ]);
            Audit::log('report.export', 'Report', $key, [
                'after' => ['exportId' => $job->id, 'format' => $format, 'rows' => count($report['rows']), 'filters' => $filters],
            ]);

            return $job;
        });

        $result = ['id' => $job->id, 'format' => $format, 'filename' => $filename];
        if ($format === 'CSV') {
            $result['csv'] = Csv::build($report['columns'], $report['rows']);
        } else {
            $result['pdfBase64'] = base64_encode($this->pdf($report, $filters, $job->id, $now));
        }
        $result['expiresAt'] = Api::ts($expiresAt);

        return response()->json($result);
    }

    private function pdf(array $report, array $filters, string $exportId, \DateTimeInterface $now): string
    {
        $meta = $report['meta'];
        $minute = static fn (string $iso): string => str_replace('T', ' ', substr($iso, 0, 16));
        $described = [];
        foreach ($filters as $name => $value) {
            $described[] = "$name: $value";
        }
        $ctx = Ctx::get();
        $who = $ctx->employee?->display_name ?? $ctx->user?->display_name ?? $ctx->user?->email ?? 'Unknown';
        $hours = (int) config('portal.exports.ttl_hours', 24);

        return PdfWriter::build([
            'title' => $report['title'],
            'subtitle' => (Ctx::org()?->name ?? 'Workforce').' Workforce · '.($described !== [] ? implode(' · ', $described) : 'No filters'),
            'meta' => "Timezone {$meta['timezone']} | Generated {$minute($meta['generatedAt'])} UTC | Data cutoff {$minute($meta['dataCutoff'])} UTC | Policy v{$meta['policyVersion']} | {$meta['state']}",
            'watermark' => "Exported by $who · ".$now->format('Y-m-d H:i').' UTC · Export '.substr($exportId, 0, 8),
            'columns' => $report['columns'],
            'rows' => $report['rows'],
            'footerNotes' => [...$report['notes'], "Values outside the exporter's authorization are omitted or shown as Restricted. Download link expires in $hours hours."],
        ]);
    }

    /** Normalized, non-empty filters as they were applied (for the export record and the audit trail). */
    private function appliedFilters(array $input): array
    {
        return array_filter(ReportBuilder::filters($input), static fn ($v) => $v !== null);
    }
}
