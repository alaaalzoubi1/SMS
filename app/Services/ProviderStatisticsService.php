<?php

namespace App\Services;

use App\Models\Doctor;
use App\Models\DoctorReservation;
use App\Models\Hospital;
use App\Models\HospitalServiceReservation;
use App\Models\Nurse;
use App\Models\NurseReservation;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Reservation / revenue statistics for doctors, nurses and hospitals.
 *
 * Used by:
 *  - the provider apps   (GET api/doctor/statistics, GET api/hospital/statistics,
 *                          GET api/nurse/statistics already existed)
 *  - the admin dashboard (GET api/admin/{doctor|nurse|hospital}/{id}/statistics
 *                          and the providers report).
 *
 * The period filters on the reservation's `created_at` (when the request was
 * received), exactly like the original nurse statistics endpoint.
 */
class ProviderStatisticsService
{
    public const RANGES = ['today', 'week', 'month', 'year', 'custom', 'all'];

    /**
     * Validation rules shared by every statistics endpoint.
     */
    public static function rules(): array
    {
        return [
            'range' => 'nullable|in:' . implode(',', self::RANGES),
            'from'  => 'required_if:range,custom|nullable|date',
            'to'    => 'required_if:range,custom|nullable|date|after_or_equal:from',
        ];
    }

    /**
     * @return array{0:string,1:?Carbon,2:?Carbon}
     */
    public function resolveRange(Request $request, string $default = 'today'): array
    {
        $range = $request->input('range', $default);

        return match ($range) {
            'today'  => [$range, now()->startOfDay(), now()->endOfDay()],
            'week'   => [$range, now()->startOfWeek(), now()->endOfWeek()],
            'month'  => [$range, now()->startOfMonth(), now()->endOfMonth()],
            'year'   => [$range, now()->startOfYear(), now()->endOfYear()],
            'custom' => [
                $range,
                Carbon::parse($request->input('from'))->startOfDay(),
                Carbon::parse($request->input('to'))->endOfDay(),
            ],
            default  => ['all', null, null],
        };
    }

    public function doctor(Doctor $doctor, ?Carbon $from, ?Carbon $to): array
    {
        $base = DoctorReservation::query()
            ->where('doctor_reservations.doctor_id', $doctor->id)
            ->when($from && $to, fn ($q) => $q->whereBetween('doctor_reservations.created_at', [$from, $to]));

        $counts = (clone $base)
            ->selectRaw("
                COUNT(*) as total_reservations,
                COALESCE(SUM(status = 'pending'), 0)   as pending_count,
                COALESCE(SUM(status = 'approved'), 0)  as approved_count,
                COALESCE(SUM(status = 'completed'), 0) as completed_count,
                COALESCE(SUM(status = 'rejected'), 0)  as rejected_count,
                COALESCE(SUM(status = 'cancelled'), 0) as cancelled_count,
                COALESCE(SUM(reserved_by_admin = 1), 0) as admin_reservations_count
            ")
            ->first();

        $revenue = (clone $base)
            ->where('doctor_reservations.status', 'completed')
            ->join('doctor_services', 'doctor_services.id', '=', 'doctor_reservations.doctor_service_id')
            ->sum('doctor_services.price');

        return [
            'data' => $this->normalizeCounts($counts) + [
                'total_revenue' => round((float) $revenue, 2),
            ],
            'avg_rate'      => (float) ($doctor->avg_rating ?? 0),
            'ratings_count' => (int) ($doctor->ratings_count ?? 0),
            'services_count'      => $doctor->services()->count(),
            'working_days_count'  => $doctor->doctorWorkSchedule()->count(),
        ];
    }

    public function nurse(Nurse $nurse, ?Carbon $from, ?Carbon $to): array
    {
        $base = NurseReservation::query()
            ->where('nurse_id', $nurse->id)
            ->when($from && $to, fn ($q) => $q->whereBetween('created_at', [$from, $to]));

        $counts = (clone $base)
            ->selectRaw("
                COUNT(*) as total_reservations,
                COALESCE(SUM(status = 'pending'), 0)   as pending_count,
                COALESCE(SUM(status = 'accepted'), 0)  as accepted_count,
                COALESCE(SUM(status = 'completed'), 0) as completed_count,
                COALESCE(SUM(status = 'rejected'), 0)  as rejected_count,
                COALESCE(SUM(status = 'cancelled'), 0) as cancelled_count,
                COALESCE(SUM(reserved_by_admin = 1), 0) as admin_reservations_count,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN price ELSE 0 END), 0) as total_revenue
            ")
            ->first();

        $data = $this->normalizeCounts($counts);
        $data['total_revenue'] = round((float) ($counts->total_revenue ?? 0), 2);

        return [
            'data'          => $data,
            'avg_rate'      => (float) ($nurse->avg_rating ?? 0),
            'ratings_count' => (int) ($nurse->ratings_count ?? 0),
            'services_count' => $nurse->services()->count(),
        ];
    }

    public function hospital(Hospital $hospital, ?Carbon $from, ?Carbon $to): array
    {
        $base = HospitalServiceReservation::query()
            ->where('hospital_id', $hospital->id)
            ->when($from && $to, fn ($q) => $q->whereBetween('created_at', [$from, $to]));

        $counts = (clone $base)
            ->selectRaw("
                COUNT(*) as total_reservations,
                COALESCE(SUM(status = 'pending'), 0)   as pending_count,
                COALESCE(SUM(status = 'accepted'), 0)  as accepted_count,
                COALESCE(SUM(status = 'confirmed'), 0) as confirmed_count,
                COALESCE(SUM(status = 'finished'), 0)  as finished_count,
                COALESCE(SUM(status = 'cancelled'), 0) as cancelled_count,
                COALESCE(SUM(reserved_by_admin = 1), 0) as admin_reservations_count
            ")
            ->first();

        // final_price is computed (unit_price × inclusive days), so it is
        // summed in PHP rather than in SQL.
        $priced = (clone $base)
            ->whereIn('status', ['confirmed', 'finished'])
            ->get(['id', 'unit_price', 'start_date', 'end_date', 'status']);

        $finishedRevenue = $priced->where('status', 'finished')->sum(fn ($r) => $r->final_price);
        $runningRevenue  = $priced->where('status', 'confirmed')->sum(fn ($r) => $r->final_price);

        $services = $hospital->services()->get(['id', 'capacity']);

        return [
            'data' => $this->normalizeCounts($counts) + [
                'total_revenue'   => round((float) $finishedRevenue, 2),
                'running_revenue' => round((float) $runningRevenue, 2),
            ],
            'avg_rate'         => (float) ($hospital->avg_rating ?? 0),
            'ratings_count'    => (int) ($hospital->ratings_count ?? 0),
            'services_count'   => $services->count(),
            'available_beds'   => (int) $services->sum('capacity'),
        ];
    }

    /**
     * Wrap a stats block with the period it covers.
     */
    public function envelope(string $range, ?Carbon $from, ?Carbon $to, array $stats): array
    {
        return array_merge([
            'range' => $range,
            'from'  => $from?->toDateTimeString(),
            'to'    => $to?->toDateTimeString(),
        ], $stats);
    }

    /**
     * Aggregate reservation counts/revenue over a set of provider IDs.
     * Used for report totals (whole result, not one page).
     */
    public function aggregateForProviders(string $type, $providerIds, ?Carbon $from, ?Carbon $to): array
    {
        $ids = $providerIds;
        if (is_array($ids)) {
            $ids = collect($ids)->filter()->values();
            if ($ids->isEmpty()) {
                return ['total_reservations' => 0, 'completed_count' => 0, 'cancelled_count' => 0, 'total_revenue' => 0.0];
            }
        } elseif ($ids instanceof \Illuminate\Support\Collection) {
            $ids = $ids->filter()->values();
            if ($ids->isEmpty()) {
                return ['total_reservations' => 0, 'completed_count' => 0, 'cancelled_count' => 0, 'total_revenue' => 0.0];
            }
        }

        return match ($type) {
            'doctor' => $this->aggregateDoctorTotals($ids, $from, $to),
            'nurse' => $this->aggregateNurseTotals($ids, $from, $to),
            'hospital' => $this->aggregateHospitalTotals($ids, $from, $to),
        };
    }

    private function aggregateDoctorTotals($ids, ?Carbon $from, ?Carbon $to): array
    {
        $row = DoctorReservation::query()
            ->whereIn('doctor_reservations.doctor_id', $ids)
            ->when($from && $to, fn ($q) => $q->whereBetween('doctor_reservations.created_at', [$from, $to]))
            ->leftJoin('doctor_services', 'doctor_services.id', '=', 'doctor_reservations.doctor_service_id')
            ->selectRaw("
                COUNT(*) as total_reservations,
                COALESCE(SUM(doctor_reservations.status = 'completed'), 0) as completed_count,
                COALESCE(SUM(doctor_reservations.status = 'cancelled'), 0) as cancelled_count,
                COALESCE(SUM(CASE WHEN doctor_reservations.status = 'completed' THEN doctor_services.price ELSE 0 END), 0) as total_revenue
            ")
            ->first();

        return [
            'total_reservations' => (int) ($row->total_reservations ?? 0),
            'completed_count'    => (int) ($row->completed_count ?? 0),
            'cancelled_count'    => (int) ($row->cancelled_count ?? 0),
            'total_revenue'      => round((float) ($row->total_revenue ?? 0), 2),
        ];
    }

    private function aggregateNurseTotals($ids, ?Carbon $from, ?Carbon $to): array
    {
        $row = NurseReservation::query()
            ->whereIn('nurse_id', $ids)
            ->when($from && $to, fn ($q) => $q->whereBetween('created_at', [$from, $to]))
            ->selectRaw("
                COUNT(*) as total_reservations,
                COALESCE(SUM(status = 'completed'), 0) as completed_count,
                COALESCE(SUM(status = 'cancelled'), 0) as cancelled_count,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN price ELSE 0 END), 0) as total_revenue
            ")
            ->first();

        return [
            'total_reservations' => (int) ($row->total_reservations ?? 0),
            'completed_count'    => (int) ($row->completed_count ?? 0),
            'cancelled_count'    => (int) ($row->cancelled_count ?? 0),
            'total_revenue'      => round((float) ($row->total_revenue ?? 0), 2),
        ];
    }

    private function aggregateHospitalTotals($ids, ?Carbon $from, ?Carbon $to): array
    {
        $costExpr = $this->hospitalCostSqlExpression();
        $row = HospitalServiceReservation::query()
            ->whereIn('hospital_id', $ids)
            ->when($from && $to, fn ($q) => $q->whereBetween('created_at', [$from, $to]))
            ->selectRaw("
                COUNT(*) as total_reservations,
                COALESCE(SUM(status = 'finished'), 0) as completed_count,
                COALESCE(SUM(status = 'cancelled'), 0) as cancelled_count,
                COALESCE(SUM(CASE WHEN status = 'finished' THEN {$costExpr} ELSE 0 END), 0) as total_revenue
            ")
            ->first();

        return [
            'total_reservations' => (int) ($row->total_reservations ?? 0),
            'completed_count'    => (int) ($row->completed_count ?? 0),
            'cancelled_count'    => (int) ($row->cancelled_count ?? 0),
            'total_revenue'      => round((float) ($row->total_revenue ?? 0), 2),
        ];
    }

    /**
     * Reservation stats keyed by provider id. One (or two for hospital)
     * aggregate query per chunk/page instead of N queries per provider.
     */
    public function statsMapForProviders(string $type, $providerIds, ?Carbon $from, ?Carbon $to): array
    {
        $ids = $providerIds;
        if (is_array($ids)) {
            $ids = collect($ids)->filter()->values();
            if ($ids->isEmpty()) {
                return [];
            }
        } elseif ($ids instanceof \Illuminate\Support\Collection) {
            $ids = $ids->filter()->values();
            if ($ids->isEmpty()) {
                return [];
            }
        }
        // $ids may also be an Eloquent/Query Builder subquery (for whole-result totals).

        return match ($type) {
            'doctor' => $this->doctorStatsMap($ids, $from, $to),
            'nurse' => $this->nurseStatsMap($ids, $from, $to),
            'hospital' => $this->hospitalStatsMap($ids, $from, $to),
        };
    }

    private function doctorStatsMap($ids, ?Carbon $from, ?Carbon $to): array
    {
        $rows = DoctorReservation::query()
            ->whereIn('doctor_reservations.doctor_id', $ids)
            ->when($from && $to, fn ($q) => $q->whereBetween('doctor_reservations.created_at', [$from, $to]))
            ->leftJoin('doctor_services', 'doctor_services.id', '=', 'doctor_reservations.doctor_service_id')
            ->groupBy('doctor_reservations.doctor_id')
            ->selectRaw("
                doctor_reservations.doctor_id as provider_id,
                COUNT(*) as total_reservations,
                COALESCE(SUM(doctor_reservations.status = 'pending'), 0)   as pending_count,
                COALESCE(SUM(doctor_reservations.status = 'approved'), 0)  as approved_count,
                COALESCE(SUM(doctor_reservations.status = 'completed'), 0) as completed_count,
                COALESCE(SUM(doctor_reservations.status = 'rejected'), 0)  as rejected_count,
                COALESCE(SUM(doctor_reservations.status = 'cancelled'), 0) as cancelled_count,
                COALESCE(SUM(doctor_reservations.reserved_by_admin = 1), 0) as admin_reservations_count,
                COALESCE(SUM(CASE WHEN doctor_reservations.status = 'completed' THEN doctor_services.price ELSE 0 END), 0) as total_revenue
            ")
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->provider_id] = $this->normalizeCounts($row) + [
                'total_revenue' => round((float) ($row->total_revenue ?? 0), 2),
            ];
        }

        return $map;
    }

    private function nurseStatsMap($ids, ?Carbon $from, ?Carbon $to): array
    {
        $rows = NurseReservation::query()
            ->whereIn('nurse_id', $ids)
            ->when($from && $to, fn ($q) => $q->whereBetween('created_at', [$from, $to]))
            ->groupBy('nurse_id')
            ->selectRaw("
                nurse_id as provider_id,
                COUNT(*) as total_reservations,
                COALESCE(SUM(status = 'pending'), 0)   as pending_count,
                COALESCE(SUM(status = 'accepted'), 0)  as accepted_count,
                COALESCE(SUM(status = 'completed'), 0) as completed_count,
                COALESCE(SUM(status = 'rejected'), 0)  as rejected_count,
                COALESCE(SUM(status = 'cancelled'), 0) as cancelled_count,
                COALESCE(SUM(reserved_by_admin = 1), 0) as admin_reservations_count,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN price ELSE 0 END), 0) as total_revenue
            ")
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $arr = $this->normalizeCounts($row);
            $arr['total_revenue'] = round((float) ($row->total_revenue ?? 0), 2);
            $map[(int) $row->provider_id] = $arr;
        }

        return $map;
    }

    private function hospitalStatsMap($ids, ?Carbon $from, ?Carbon $to): array
    {
        $base = HospitalServiceReservation::query()
            ->whereIn('hospital_id', $ids)
            ->when($from && $to, fn ($q) => $q->whereBetween('created_at', [$from, $to]));

        $costExpr = $this->hospitalCostSqlExpression();

        $rows = (clone $base)
            ->groupBy('hospital_id')
            ->selectRaw("
                hospital_id as provider_id,
                COUNT(*) as total_reservations,
                COALESCE(SUM(status = 'pending'), 0)   as pending_count,
                COALESCE(SUM(status = 'accepted'), 0)  as accepted_count,
                COALESCE(SUM(status = 'confirmed'), 0) as confirmed_count,
                COALESCE(SUM(status = 'finished'), 0)  as finished_count,
                COALESCE(SUM(status = 'cancelled'), 0) as cancelled_count,
                COALESCE(SUM(reserved_by_admin = 1), 0) as admin_reservations_count,
                COALESCE(SUM(CASE WHEN status = 'finished' THEN {$costExpr} ELSE 0 END), 0) as total_revenue
            ")
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $arr = $this->normalizeCounts($row);
            $arr['total_revenue'] = round((float) ($row->total_revenue ?? 0), 2);
            $map[(int) $row->provider_id] = $arr;
        }

        return $map;
    }

    private function hospitalCostSqlExpression(): string
    {
        $days = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'sqlite'
            ? "(MAX(CAST(julianday(date(COALESCE(end_date, 'now'))) - julianday(date(start_date)) AS INTEGER), 0) + 1)"
            : "(GREATEST(DATEDIFF(DATE(COALESCE(end_date, NOW())), DATE(start_date)), 0) + 1)";

        return "CASE WHEN start_date IS NULL THEN 0 ELSE COALESCE(unit_price, 0) * {$days} END";
    }

    private function normalizeCounts($row): array
    {
        $out = [];
        foreach ((array) ($row?->getAttributes() ?? []) as $key => $value) {
            if ($key === 'total_revenue') {
                continue;
            }
            $out[$key] = (int) $value;
        }

        return $out;
    }
}
