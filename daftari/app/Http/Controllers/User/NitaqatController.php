<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Saudization (Nitaqat) headcount report. The band cut-offs differ by
 * sector and company size and change over time, so the owner enters the
 * percentages from their own Nitaqat certificate; this report only does
 * the arithmetic. Every active employee counts as one head — the official
 * weighting (e.g. part-timers, low-salary Saudis) is not applied.
 */
class NitaqatController extends Controller
{
    /** Ascending order of bands, best last. */
    public const BANDS = ['low_green' => 'Low green', 'mid_green' => 'Mid green', 'high_green' => 'High green', 'platinum' => 'Platinum'];

    public function index()
    {
        $company = Auth::user()->company;
        $employees = Employee::where('status', 'active')->orderBy('full_name')->get();

        $saudi = $employees->where('is_saudi', true)->count();
        $total = $employees->count();
        $percent = $total > 0 ? round($saudi / $total * 100, 2) : 0.0;

        $thresholds = collect($company->nitaqat_thresholds ?? [])->map(fn ($v) => $v === null || $v === '' ? null : (float) $v)->all();
        $band = $this->bandFor($percent, $thresholds, $total);
        $next = $this->nextBand($band, $thresholds);

        return view('user.nitaqat.index', [
            'saudi' => $saudi,
            'nonSaudi' => $total - $saudi,
            'total' => $total,
            'percent' => $percent,
            'thresholds' => $thresholds,
            'band' => $band,
            'bands' => self::BANDS,
            'next' => $next ? ['band' => $next['band'], 'target' => $next['target'], 'needed' => $this->saudisNeeded($saudi, $total, $next['target'])] : null,
            'employees' => $employees,
        ]);
    }

    public function update(Request $request)
    {
        $rules = [];
        foreach (array_keys(self::BANDS) as $key) {
            $rules["thresholds.$key"] = ['nullable', 'numeric', 'min:0', 'max:100'];
        }
        $data = $request->validate($rules);

        $values = array_map(fn ($v) => $v === null || $v === '' ? null : (float) $v, $data['thresholds'] ?? []);
        // Walking up the bands, each filled threshold must not drop below the previous one.
        $prev = null;
        foreach (array_keys(self::BANDS) as $key) {
            $v = $values[$key] ?? null;
            if ($v === null) {
                continue;
            }
            if ($prev !== null && $v < $prev) {
                return back()->withErrors(['thresholds' => __('Each higher band must need an equal or higher Saudi percentage than the band below it.')])->withInput();
            }
            $prev = $v;
        }

        Auth::user()->company->update(['nitaqat_thresholds' => $values]);

        return back()->with('status', __('Nitaqat thresholds saved.'));
    }

    public function bandFor(float $percent, array $thresholds, int $total): ?string
    {
        if ($total === 0 || collect($thresholds)->filter(fn ($v) => $v !== null)->isEmpty()) {
            return null;
        }

        $reached = 'red';
        foreach (array_keys(self::BANDS) as $key) {
            if (($thresholds[$key] ?? null) !== null && $percent >= $thresholds[$key]) {
                $reached = $key;
            }
        }

        return $reached;
    }

    /** @return array{band: string, target: float}|null */
    private function nextBand(?string $band, array $thresholds): ?array
    {
        if ($band === null || $band === 'platinum') {
            return null;
        }

        $keys = array_keys(self::BANDS);
        $start = $band === 'red' ? 0 : array_search($band, $keys, true) + 1;
        for ($i = $start; $i < count($keys); $i++) {
            if (($thresholds[$keys[$i]] ?? null) !== null) {
                return ['band' => $keys[$i], 'target' => (float) $thresholds[$keys[$i]]];
            }
        }

        return null;
    }

    /** Extra Saudi hires needed so (saudi + x) / (total + x) reaches the target percent. */
    private function saudisNeeded(int $saudi, int $total, float $target): int
    {
        if ($target >= 100) {
            return $saudi >= $total && $total > 0 ? 0 : 0;
        }
        $p = $target / 100;
        $x = ($p * $total - $saudi) / (1 - $p);

        return max(0, (int) ceil(round($x, 6)));
    }
}
