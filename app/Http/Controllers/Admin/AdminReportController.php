<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\FiltersProviderAccounts;
use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\Hospital;
use App\Models\Nurse;
use App\Services\ProviderStatisticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET api/admin/reports/providers
 *
 * Detailed per-account report for doctors, nurses or hospitals, filtered by
 * province (and every other admin account filter), used to follow up and
 * claim the platform's dues in an organised way.
 *
 * Query:
 *   type        – doctor | nurse | hospital            (required)
 *   range/from/to – reservation period (default: all), see ProviderStatisticsService
 *   province_id, is_suspended, is_approved, subscription, created_from,
 *   created_to, trashed, sort                          – see FiltersProviderAccounts
 *   format      – json (default) | csv  (CSV opens directly in Excel, Arabic OK)
 *   per_page    – json only, 1..200 (default 50)
 *
 * NOTE: dues are calculated by the dedicated endpoint GET api/admin/dues
 * (AdminDuesController); `dues` stays null in this account report.
 */
class AdminReportController extends Controller
{
    use FiltersProviderAccounts;

    public function __construct(protected ProviderStatisticsService $stats)
    {
    }

    public function providers(Request $request): JsonResponse|StreamedResponse
    {
        $request->validate(array_merge(
            $this->accountFilterRules(),
            ProviderStatisticsService::rules(),
            [
                'type'     => 'required|in:doctor,nurse,hospital',
                'format'   => 'nullable|in:json,csv',
                'per_page' => 'nullable|integer|min:1|max:200',
            ]
        ), [
            'type.required' => 'يجب تحديد نوع الحسابات: doctor أو nurse أو hospital.',
        ]);

        [$range, $from, $to] = $this->stats->resolveRange($request, 'all');

        $type = $request->input('type');

        $query = match ($type) {
            'doctor'   => Doctor::query()->with(array_merge($this->withAccount(), ['province:id,name_ar,name_en', 'specialization:id,name_ar'])),
            'nurse'    => Nurse::query()->with(array_merge($this->withAccount(), ['province:id,name_ar,name_en'])),
            'hospital' => Hospital::query()->with(array_merge($this->withAccount(), ['province:id,name_ar,name_en'])),
        };

        $this->applyAccountFilters($query, $request);

        $makeRow = function ($provider, array $data) use ($type) {
            $completed = (int) ($data['completed_count'] ?? ($data['finished_count'] ?? 0));
            $pendingLike = (int) (($data['pending_count'] ?? 0) + ($data['approved_count'] ?? 0) + ($data['accepted_count'] ?? 0) + ($data['confirmed_count'] ?? 0));

            return [
                'id'                      => $provider->id,
                'provider_type'           => $type,
                'full_name'               => $provider->full_name,
                'phone_number'            => $provider->account?->phone_number,
                'email'                   => $provider->account?->email,
                'province'                => $provider->province?->name_ar,
                'specialization'          => $type === 'doctor' ? $provider->specialization?->name_ar : null,
                'account_created_at'      => $provider->created_at?->toDateString(),
                'is_suspended'            => (bool) $provider->account?->is_suspended,
                'is_deleted'              => method_exists($provider, 'trashed') && $provider->trashed(),
                'subscription_expires_at' => $provider->account?->subscription_expires_at?->toDateTimeString(),
                'total_reservations'      => (int) ($data['total_reservations'] ?? 0),
                'completed_reservations'  => $completed,
                'cancelled_reservations'  => (int) ($data['cancelled_count'] ?? 0),
                'rejected_reservations'   => (int) ($data['rejected_count'] ?? 0),
                'in_progress_reservations'=> $pendingLike,
                'admin_reservations'      => (int) ($data['admin_reservations_count'] ?? 0),
                'total_revenue'           => round((float) ($data['total_revenue'] ?? 0), 2),
                'dues'                    => null, // see GET api/admin/dues
            ];
        };

        if ($request->input('format') === 'csv') {
            return $this->csvResponse($query, $makeRow, $type, $from, $to);
        }

        $totals = $this->aggregateTotals($type, clone $query, $from, $to);

        $page = $query->paginate($request->input('per_page', 50));
        $providers = $page->getCollection();
        $statsMap = $this->stats->statsMapForProviders($type, $providers->pluck('id'), $from, $to);
        $rows = $providers->map(fn ($provider) => $makeRow($provider, $statsMap[$provider->id] ?? []));

        return response()->json([
            'type'  => $type,
            'range' => $range,
            'from'  => $from?->toDateTimeString(),
            'to'    => $to?->toDateTimeString(),
            'totals' => $totals + [
                'accounts' => $page->total(),
                'note'     => 'المجاميع تخص كل النتائج المطابقة للفلاتر (وليس الصفحة الحالية فقط). المستحقات تُحسب من GET api/admin/dues.',
            ],
            'dues_rule_defined' => false,
            'data' => $rows,
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'per_page'     => $page->perPage(),
                'total'        => $page->total(),
            ],
        ]);
    }

    /**
     * Whole-result aggregates (not just the current page). Uses aggregate
     * SQL (GROUP BY provider_id) so it stays a small fixed number of queries.
     */
    private function aggregateTotals(string $type, $providerQuery, $from, $to): array
    {
        $idSubquery = (clone $providerQuery)->select((new (match ($type) {
            'doctor' => Doctor::class,
            'nurse' => Nurse::class,
            'hospital' => Hospital::class,
        }))->getTable() . '.id');

        $stats = $this->stats->aggregateForProviders($type, $idSubquery, $from, $to);

        return [
            'total_reservations'     => (int) ($stats['total_reservations'] ?? 0),
            'completed_reservations' => (int) ($stats['completed_count'] ?? 0),
            'cancelled_reservations' => (int) ($stats['cancelled_count'] ?? 0),
            'total_revenue'          => round((float) ($stats['total_revenue'] ?? 0), 2),
        ];
    }

    private function csvResponse($query, callable $makeRow, string $type, $from, $to): StreamedResponse
    {
        $headers = [
            'id'                       => 'المعرف',
            'provider_type'            => 'نوع مقدم الخدمة',
            'full_name'                => 'الاسم',
            'phone_number'             => 'الهاتف',
            'email'                    => 'البريد',
            'province'                 => 'المحافظة',
            'specialization'           => 'الاختصاص',
            'account_created_at'       => 'تاريخ إنشاء الحساب',
            'is_suspended'             => 'موقوف',
            'is_deleted'               => 'محذوف',
            'subscription_expires_at'  => 'انتهاء الاشتراك',
            'total_reservations'       => 'إجمالي الحجوزات',
            'completed_reservations'   => 'الحجوزات المكتملة',
            'cancelled_reservations'   => 'الحجوزات الملغاة',
            'rejected_reservations'    => 'الحجوزات المرفوضة',
            'in_progress_reservations' => 'الحجوزات الجارية/المعلقة',
            'admin_reservations'       => 'حجوزات الأدمن',
            'total_revenue'            => 'إجمالي الإيرادات',
            'dues'                     => 'المستحقات',
        ];

        $filename = "report_{$type}_" . now()->format('Y_m_d_His') . '.csv';

        return response()->streamDownload(function () use ($query, $makeRow, $headers, $type, $from, $to) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows Arabic correctly
            fputcsv($out, array_values($headers));

            // Chunk to avoid loading the whole provider set into memory.
            // Stats are fetched once per chunk (aggregate GROUP BY), not per provider.
            $query->chunk(200, function ($providers) use ($out, $makeRow, $headers, $type, $from, $to) {
                $statsMap = $this->stats->statsMapForProviders($type, $providers->pluck('id'), $from, $to);

                foreach ($providers as $provider) {
                    $row = $makeRow($provider, $statsMap[$provider->id] ?? []);
                    $line = [];
                    foreach (array_keys($headers) as $key) {
                        $value = $row[$key] ?? '';
                        $line[] = is_bool($value) ? ($value ? 'نعم' : 'لا') : $value;
                    }
                    fputcsv($out, $line);
                }
                if (function_exists('flush')) {
                    flush();
                }
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
