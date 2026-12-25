<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminOperationsReportController extends Controller
{
    public function index(Request $request): JsonResponse|StreamedResponse
    {
        $validated = $request->validate([
            'provider_type' => 'nullable|in:doctor,nurse,hospital,all',
            'date_basis'    => 'nullable|in:created_at,service_date',
            'date'          => 'nullable|date',
            'from'          => 'nullable|date',
            'to'            => 'nullable|date|after_or_equal:from',
            'status'        => 'nullable|string',
            'statuses'      => 'nullable|array',
            'statuses.*'    => 'nullable|string',
            'province_id'   => 'nullable|integer|exists:provinces,id',
            'reserved_by_admin' => 'nullable',
            'format'        => 'nullable|in:json,csv',
            'per_page'      => 'nullable|integer|min:1|max:200',
            'page'          => 'nullable|integer|min:1',
            'sort'          => 'nullable|in:date_desc,date_asc',
        ]);

        $providerType = $validated['provider_type'] ?? 'all';
        if ($providerType === 'all') {
            $providerType = null;
        }

        $dateBasis = $validated['date_basis'] ?? 'created_at';
        $from = isset($validated['from']) ? Carbon::parse($validated['from'])->startOfDay() : null;
        $to = isset($validated['to']) ? Carbon::parse($validated['to'])->endOfDay() : null;
        if (isset($validated['date'])) {
            $from = Carbon::parse($validated['date'])->startOfDay();
            $to = Carbon::parse($validated['date'])->endOfDay();
        }

        $statuses = [];
        if (!empty($validated['status'])) {
            $statuses[] = $validated['status'];
        }
        if (!empty($validated['statuses'])) {
            $statuses = array_merge($statuses, array_filter((array) $validated['statuses']));
        }
        $statuses = array_values(array_unique($statuses));

        $reservedByAdmin = null;
        if ($request->has('reserved_by_admin') && $request->input('reserved_by_admin') !== null && $request->input('reserved_by_admin') !== '') {
            $raw = $request->input('reserved_by_admin');
            if (in_array($raw, [true, false, 0, 1, '0', '1', 'true', 'false'], true)) {
                $reservedByAdmin = filter_var($raw, FILTER_VALIDATE_BOOLEAN);
            }
        }

        $query = $this->buildQuery($providerType, $dateBasis, $from, $to, $statuses, $validated['province_id'] ?? null, $reservedByAdmin);

        $sort = $validated['sort'] ?? 'date_desc';
        $query->orderBy('operation_date', $sort === 'date_asc' ? 'asc' : 'desc')->orderByDesc('reservation_id');

        if (($validated['format'] ?? 'json') === 'csv') {
            return $this->csv($query);
        }

        $perPage = (int) ($validated['per_page'] ?? 50);
        $page = $query->paginate($perPage);

        return response()->json([
            'filters' => [
                'provider_type' => $providerType ?? 'all',
                'date_basis' => $dateBasis,
                'from' => $from?->toDateTimeString(),
                'to' => $to?->toDateTimeString(),
                'statuses' => $statuses,
                'province_id' => isset($validated['province_id']) ? (int) $validated['province_id'] : null,
                'reserved_by_admin' => $request->has('reserved_by_admin') ? $reservedByAdmin : null,
            ],
            'data' => $page->items(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'notes' => [
                'date_basis_created_at' => 'تاريخ إنشاء الطلب.',
                'date_basis_service_date' => 'موعد/تاريخ الخدمة (موعد الطبيب/بداية التمريض/بداية خدمة المشفى).',
                'completion_date' => 'لا يوجد حقل وقت اكتمال فعلي محفوظ حالياً؛ لذلك لا يتم توليد تاريخ اكتمال تقديري.',
            ],
        ]);
    }

    private function buildQuery(?string $providerType, string $dateBasis, ?Carbon $from, ?Carbon $to, array $statuses, $provinceId, $reservedByAdmin)
    {
        $queries = [];

        if ($providerType === null || $providerType === 'doctor') {
            $q = DB::table('doctor_reservations as r')
                ->join('doctors as p', 'p.id', '=', 'r.doctor_id')
                ->leftJoin('accounts as pa', 'pa.id', '=', 'p.account_id')
                ->leftJoin('users as u', 'u.id', '=', 'r.user_id')
                ->leftJoin('accounts as ua', 'ua.id', '=', 'u.account_id')
                ->leftJoin('doctor_services as ds', 'ds.id', '=', 'r.doctor_service_id')
                ->leftJoin('provinces as prov', 'prov.id', '=', 'p.province_id')
                ->whereNull('r.deleted_at')
                ->selectRaw("r.id as reservation_id, 'doctor' as provider_type, r.created_at as operation_created_at, r.date as service_date, " . $this->dateExpr('doctor', $dateBasis) . " as operation_date, u.full_name as beneficiary_name, COALESCE(u.phone, ua.phone_number) as beneficiary_phone, r.doctor_id as provider_id, p.full_name as provider_name, pa.phone_number as provider_phone, ds.name as service_name, r.status as status, r.reserved_by_admin as reserved_by_admin, prov.name_ar as province_name, r.date as reservation_date, r.start_time as start_time, r.end_time as end_time");
            $this->applyCommonFilters($q, 'doctor', $dateBasis, $from, $to, $statuses, $provinceId, $reservedByAdmin);
            $queries[] = $q;
        }

        if ($providerType === null || $providerType === 'nurse') {
            $q = DB::table('nurse_reservations as r')
                ->join('nurses as p', 'p.id', '=', 'r.nurse_id')
                ->leftJoin('accounts as pa', 'pa.id', '=', 'p.account_id')
                ->leftJoin('users as u', 'u.id', '=', 'r.user_id')
                ->leftJoin('accounts as ua', 'ua.id', '=', 'u.account_id')
                ->leftJoin('nurse_services as ns', 'ns.id', '=', 'r.nurse_service_id')
                ->leftJoin('services as s', 's.id', '=', 'ns.service_id')
                ->leftJoin('provinces as prov', 'prov.id', '=', 'p.province_id')
                ->whereNull('r.deleted_at')
                ->selectRaw("r.id as reservation_id, 'nurse' as provider_type, r.created_at as operation_created_at, DATE(r.start_at) as service_date, " . $this->dateExpr('nurse', $dateBasis) . " as operation_date, u.full_name as beneficiary_name, COALESCE(u.phone, ua.phone_number) as beneficiary_phone, r.nurse_id as provider_id, p.full_name as provider_name, pa.phone_number as provider_phone, COALESCE(s.service_name, '') as service_name, r.status as status, r.reserved_by_admin as reserved_by_admin, prov.name_ar as province_name, DATE(r.start_at) as reservation_date, TIME(r.start_at) as start_time, TIME(r.end_at) as end_time");
            $this->applyCommonFilters($q, 'nurse', $dateBasis, $from, $to, $statuses, $provinceId, $reservedByAdmin);
            $queries[] = $q;
        }

        if ($providerType === null || $providerType === 'hospital') {
            $q = DB::table('hospital_service_reservations as r')
                ->join('hospitals as p', 'p.id', '=', 'r.hospital_id')
                ->leftJoin('accounts as pa', 'pa.id', '=', 'p.account_id')
                ->leftJoin('users as u', 'u.id', '=', 'r.user_id')
                ->leftJoin('accounts as ua', 'ua.id', '=', 'u.account_id')
                ->leftJoin('hospital_services as hs', 'hs.id', '=', 'r.hospital_service_id')
                ->leftJoin('services as s', 's.id', '=', 'hs.service_id')
                ->leftJoin('provinces as prov', 'prov.id', '=', 'p.province_id')
                ->whereNull('r.deleted_at')
                ->selectRaw("r.id as reservation_id, 'hospital' as provider_type, r.created_at as operation_created_at, DATE(r.start_date) as service_date, " . $this->dateExpr('hospital', $dateBasis) . " as operation_date, u.full_name as beneficiary_name, COALESCE(u.phone, ua.phone_number) as beneficiary_phone, r.hospital_id as provider_id, p.full_name as provider_name, pa.phone_number as provider_phone, COALESCE(s.service_name, '') as service_name, r.status as status, r.reserved_by_admin as reserved_by_admin, prov.name_ar as province_name, DATE(r.start_date) as reservation_date, NULL as start_time, DATE(r.end_date) as end_time");
            $this->applyCommonFilters($q, 'hospital', $dateBasis, $from, $to, $statuses, $provinceId, $reservedByAdmin);
            $queries[] = $q;
        }

        $union = array_shift($queries);
        foreach ($queries as $q) {
            $union->unionAll($q);
        }

        return DB::query()->fromSub($union, 'ops');
    }

    private function dateExpr(string $type, string $basis): string
    {
        if ($basis === 'service_date') {
            return match ($type) {
                'doctor' => 'r.date',
                'nurse' => 'r.start_at',
                'hospital' => 'r.start_date',
            };
        }

        return 'r.created_at';
    }

    private function applyCommonFilters($q, string $type, string $dateBasis, ?Carbon $from, ?Carbon $to, array $statuses, $provinceId, $reservedByAdmin): void
    {
        $dateColumn = $this->dateExpr($type, $dateBasis);

        if ($from && $to) {
            $q->whereBetween($dateColumn, [$from, $to]);
        } elseif ($from) {
            $q->where($dateColumn, '>=', $from);
        } elseif ($to) {
            $q->where($dateColumn, '<=', $to);
        }

        if (!empty($statuses)) {
            $q->whereIn('r.status', $statuses);
        }

        if ($provinceId) {
            $q->where('p.province_id', $provinceId);
        }

        if ($reservedByAdmin !== null) {
            $q->where('r.reserved_by_admin', (bool) $reservedByAdmin);
        }
    }

    private function csv($query): StreamedResponse
    {
        $headers = [
            'reservation_id' => 'رقم العملية',
            'provider_type' => 'نوع مقدم الخدمة',
            'operation_date' => 'تاريخ العملية',
            'operation_created_at' => 'تاريخ إنشاء الطلب',
            'service_date' => 'موعد/تاريخ الخدمة',
            'beneficiary_name' => 'اسم المستفيد',
            'beneficiary_phone' => 'رقم هاتف المستفيد',
            'provider_name' => 'اسم مقدم الخدمة',
            'provider_phone' => 'هاتف مقدم الخدمة',
            'service_name' => 'نوع/اسم الخدمة',
            'status' => 'حالة الخدمة',
            'province_name' => 'المحافظة',
            'reserved_by_admin' => 'محجوز من الأدمن',
        ];

        $filename = 'operations_report_' . now()->format('Y_m_d_His') . '.csv';

        return response()->streamDownload(function () use ($query, $headers) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_values($headers));

            $query->chunk(500, function ($rows) use ($out, $headers) {
                foreach ($rows as $row) {
                    $row = (array) $row;
                    $line = [];
                    foreach (array_keys($headers) as $key) {
                        $value = $row[$key] ?? '';
                        if ($key === 'reserved_by_admin') {
                            $value = (int) $value === 1 ? 'نعم' : 'لا';
                        }
                        $line[] = $value;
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
