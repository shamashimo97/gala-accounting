<?php

namespace App\Services\MasterData;

use App\Models\Property;
use Illuminate\Support\Collection;

/**
 * Finds the property a line of text (a sheet cell, an SOA header, a bank narration) is about.
 *
 * Only a sure match is "exact" and may be applied without asking:
 *  - the property ID (PR0014), or
 *  - building AND unit number together pointing at one property, or
 *  - the official name / a Hostaway listing name written out in full.
 * Everything else (a unit number alone, a building alone, a near-miss spelling) is "confirm":
 * candidates are offered and a person picks. Unit numbers repeat across buildings
 * (Marina View 504 vs Bay Central 504), so a unit number alone is never applied.
 */
class PropertyMatcher
{
    /** Words that do not tell buildings apart. */
    private const GENERIC = ['tower', 'towers', 'twr', 'building', 'bldg', 'residence', 'residences', 'the', 'by', 'at', 'apartment', 'apartments', 'apt', 'unit', 'dubai', 'block', 'phase'];

    /** @var Collection<int, array{property: Property, building: string, words: list<string>, unit: string, names: list<string>}>|null */
    private ?Collection $index = null;

    /**
     * @return array{status: 'exact'|'confirm'|'none', property: ?Property, candidates: list<Property>, reason: string}
     */
    public function match(?string $text): array
    {
        $raw = (string) $text;
        $t = ' '.self::norm($raw).' ';

        if (trim($t) === '') {
            return $this->none();
        }

        $index = $this->index();

        // 1. The property ID.
        if (preg_match('/\bPR\s?-?(\d{4})\b/i', $raw, $m)) {
            $hit = $index->first(fn ($p) => $p['property']->code === 'PR'.$m[1]);
            if ($hit) {
                return $this->exact($hit['property'], 'Property ID');
            }
        }

        // 2. Building + unit together.
        $buildingHits = $index->filter(fn ($p) => $this->hasBuilding($t, $p));
        $unitHits = $index->filter(fn ($p) => $p['unit'] !== '' && str_contains($t, ' '.$p['unit'].' '));
        $both = $buildingHits->intersectByKeys($unitHits);

        if ($both->count() === 1) {
            return $this->exact($both->first()['property'], 'Building + unit');
        }

        // 3. Full official name or Hostaway listing name.
        $named = $index->filter(fn ($p) => collect($p['names'])->contains(fn ($n) => strlen($n) >= 4 && str_contains($t, ' '.$n.' ')));
        if ($named->count() === 1) {
            return $this->exact($named->first()['property'], 'Name');
        }

        if ($both->count() > 1) {
            return $this->confirm($both, 'Building and unit fit more than one property');
        }
        if ($named->count() > 1) {
            return $this->confirm($named, 'Name fits more than one property');
        }
        if ($unitHits->isNotEmpty()) {
            $why = $unitHits->count() > 1 ? 'Unit number only, and '.$unitHits->count().' properties share it' : 'Unit number only, no building';

            return $this->confirm($buildingHits->isNotEmpty() ? $unitHits->merge($buildingHits)->unique(fn ($p) => $p['property']->id) : $unitHits, $why);
        }
        if ($buildingHits->isNotEmpty()) {
            return $this->confirm($buildingHits, 'Building only, no unit number');
        }

        // 4. Near-miss spelling.
        $scored = $index->map(function ($p) use ($t) {
            $best = 0.0;
            foreach ($p['names'] as $n) {
                similar_text(trim($t), $n, $pct);
                $best = max($best, $pct);
            }

            return $p + ['score' => $best];
        })->filter(fn ($p) => $p['score'] >= 70)->sortByDesc('score')->take(3);

        return $scored->isNotEmpty() ? $this->confirm($scored, 'Close spelling, not exact') : $this->none();
    }

    public static function norm(string $s): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($s))));
    }

    private function hasBuilding(string $t, array $p): bool
    {
        if ($p['building'] === '') {
            return false;
        }
        if (str_contains($t, ' '.$p['building'].' ')) {
            return true;
        }

        // Every distinctive word present ("Marina View Twr" still finds "Marina View Tower").
        return $p['words'] !== [] && collect($p['words'])->every(fn ($w) => str_contains($t, ' '.$w.' '));
    }

    private function index(): Collection
    {
        return $this->index ??= Property::with('listings')->get()->map(function (Property $p) {
            $building = self::norm((string) $p->building);
            $unit = self::norm((string) $p->unit_no);
            $names = collect([$p->official_name, trim($p->building.' '.$p->unit_no)])
                ->merge($p->listings->pluck('name'))
                ->map(fn ($n) => self::norm((string) $n))->filter(fn ($n) => $n !== '' && $n !== $unit)->unique()->values()->all();

            return [
                'property' => $p,
                'building' => $building,
                'words' => array_values(array_diff(explode(' ', $building), self::GENERIC, [''])),
                'unit' => $unit,
                'names' => $names,
            ];
        })->keyBy(fn ($p) => $p['property']->id);
    }

    private function exact(Property $p, string $reason): array
    {
        return ['status' => 'exact', 'property' => $p, 'candidates' => [$p], 'reason' => $reason];
    }

    private function confirm(Collection $hits, string $reason): array
    {
        return ['status' => 'confirm', 'property' => null, 'candidates' => $hits->pluck('property')->values()->all(), 'reason' => $reason];
    }

    private function none(): array
    {
        return ['status' => 'none', 'property' => null, 'candidates' => [], 'reason' => 'No property found'];
    }
}
