<?php

namespace App\Services;

use App\Contracts\Repositories\OpsStationMappingRepositoryInterface;
use App\Exceptions\SsoAuthenticationException;
use App\Models\OpsStationMapping;
use App\Models\Station;
use App\Support\OpsStationName;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class OpsStationMappingService
{
    private const COLUMNS = ['ops_id', 'ops_name', 'ops_line', 'status', 'station_code', 'station_line', 'reason', 'candidates'];

    public function __construct(
        private OpsStationMappingRepositoryInterface $mappings,
        private AuditService $audit,
    ) {}

    public function resolve(string $fullName): Station
    {
        return $this->forLogin($fullName)->station ?? throw new SsoAuthenticationException('station_line_required');
    }

    public function forLogin(string $fullName): OpsStationMapping
    {
        $name = OpsStationName::normalize($fullName);
        $mapping = $this->mappings->findByNormalizedName($name);

        // MySQL collations can compare distinct accented spellings as equal.
        if ($mapping === null || $mapping->normalized_name !== $name) {
            throw new SsoAuthenticationException('station_mapping_required');
        }

        if ($mapping->status === 'choose_line') {
            if (! $this->validChoices($mapping)) {
                throw new SsoAuthenticationException('station_unavailable');
            }

            return $mapping;
        }

        if ($mapping->status !== 'mapped') {
            throw new SsoAuthenticationException('station_mapping_review_required');
        }

        if ($mapping->station === null || ! $mapping->station->is_active) {
            throw new SsoAuthenticationException('station_unavailable');
        }

        return $mapping;
    }

    public function memoChoices(string $name): Collection
    {
        $mapping = $this->mappings->findByNormalizedName($name);
        abort_unless($mapping && $mapping->normalized_name === $name && $mapping->status === 'choose_line'
            && $this->validChoices($mapping), 403, 'Station mapping changed. Sign in again.');

        return $mapping->lineStations;
    }

    private function validChoices(OpsStationMapping $mapping): bool
    {
        $lines = explode('/', substr($mapping->ops_line, 2));
        $stations = $mapping->lineStations;
        $storedLines = $stations->pluck('pivot.line_code')->unique()->sort()->values()->all();
        sort($lines);

        return $mapping->station_id === null && $stations->count() >= 2 && $storedLines === $lines
            && $stations->every(fn (Station $station): bool => in_array($station->pivot->line_code, $lines, true)
                && $this->matchesLine($station, $station->pivot->station_name ?? $mapping->normalized_name, $station->pivot->line_code));
    }

    private function matchesLine(Station $station, string $name, string $line): bool
    {
        return $station->is_active && $station->metroLine?->is_active
            && $station->metroLine->code === $line
            && ($station->line_code === null || $station->line_code === $line)
            && OpsStationName::normalize($station->name) === $name;
    }

    private function lineChoices(array $row, Collection $stations): array
    {
        $name = OpsStationName::normalize($row['ops_name']);
        $choices = [];
        $codes = $row['station_code'] !== '' ? explode(';', $row['station_code']) : null;
        foreach (explode('/', $row['station_line']) as $index => $line) {
            $matches = $stations->filter(fn (Station $station): bool => $codes !== null
                ? $station->code === $codes[$index] && $this->matchesLine($station, OpsStationName::normalize($station->name), $line)
                : $this->matchesLine($station, $name, $line));
            if ($matches->count() !== 1) {
                return [];
            }
            $choices[$matches->first()->id] = ['line_code' => $line, 'station_name' => OpsStationName::normalize($matches->first()->name)];
        }

        return $choices;
    }

    /** @return array{mapped: int, review: array, changed: int, unchanged: int} */
    public function import(string $path, bool $dryRun = false): array
    {
        $rows = $this->readRows($path);

        return DB::transaction(function () use ($rows, $dryRun): array {
            $existing = $this->mappings->lockForImport()->keyBy('ops_id');
            $stations = $this->mappings->stationsForImport()->keyBy('code');
            $result = ['mapped' => 0, 'choose_line' => 0, 'review' => [], 'changed' => 0, 'unchanged' => 0];

            foreach ($rows as $row) {
                $station = null;
                $choices = [];
                if ($row['status'] === 'choose_line') {
                    $choices = $this->lineChoices($row, $stations);
                    if ($choices === []) {
                        $row['status'] = 'review';
                        $row['reason'] = 'Each approved candidate must refer to one active station on its approved line.';
                    }
                }
                if ($row['status'] === 'mapped') {
                    $station = $stations->get($row['station_code']);
                    if ($station === null || ! $station->is_active
                        || (string) ($station->line_code ?? $station->metroLine?->code) !== $row['station_line']) {
                        $row['status'] = 'review';
                        $row['reason'] = "Local database mismatch: [{$row['station_code']}] is missing, inactive, or not on line [{$row['station_line']}]. Verify the supplied CSV target against this database.";
                        $station = null;
                    }
                }

                if ($row['status'] !== 'review') {
                    $result[$row['status']]++;
                } else {
                    $result['review'][] = [$row['ops_id'], $row['ops_name'], $row['ops_line'], $row['reason'], $row['candidates']];
                }

                $attributes = [
                    'ops_id' => (int) $row['ops_id'],
                    'ops_name' => $row['ops_name'],
                    'normalized_name' => OpsStationName::normalize($row['ops_name']),
                    'ops_line' => $row['ops_line'],
                    'station_id' => $station?->id,
                    'status' => $row['status'],
                    'reason' => $row['reason'],
                    'candidates' => $row['candidates'] !== '' ? $row['candidates'] : null,
                ];
                $mapping = $existing->get((int) $row['ops_id']) ?? new OpsStationMapping;
                $before = $mapping->exists ? $mapping->only(array_keys($attributes)) : [];
                $previousChoices = $mapping->exists ? $mapping->lineStations->mapWithKeys(
                    fn (Station $target): array => [$target->id => ['line_code' => $target->pivot->line_code, 'station_name' => $target->pivot->station_name]],
                )->all() : [];
                $mapping->fill($attributes);

                if ($mapping->exists && ! $mapping->isDirty() && $previousChoices == $choices) {
                    $result['unchanged']++;

                    continue;
                }

                if (! $dryRun) {
                    $this->mappings->saveImported($mapping, $choices);
                    if ($previousChoices !== []) {
                        $before['line_choices'] = $previousChoices;
                    }
                    $this->audit->record($mapping, null, 'sso.station_mapping_imported', $before, $attributes + ['line_choices' => $choices]);
                }
                $result['changed']++;
            }

            return $result;
        });
    }

    /** @return list<array<string, string>> */
    private function readRows(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('The OPS station mapping CSV is not readable.');
        }

        $file = fopen($path, 'r');
        if ($file === false) {
            throw new RuntimeException('The OPS station mapping CSV could not be opened.');
        }

        try {
            $header = fgetcsv($file, escape: '');
            if ($header !== false) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0] ?? '');
            }
            if ($header !== self::COLUMNS) {
                throw new RuntimeException('Mapping CSV columns must be: '.implode(',', self::COLUMNS));
            }

            $rows = $ids = $names = [];
            while (($values = fgetcsv($file, escape: '')) !== false) {
                if ($values === [null]) {
                    continue;
                }
                if (count($values) !== count(self::COLUMNS)) {
                    throw new RuntimeException('Mapping CSV has a row with an invalid column count.');
                }
                $row = array_combine(self::COLUMNS, array_map(trim(...), $values));
                $name = OpsStationName::normalize($row['ops_name']);
                if (! preg_match('/^[1-9][0-9]{0,8}$/D', $row['ops_id']) || $name === '' || strlen($name) > 50
                    || $row['ops_line'] === '' || mb_strlen($row['ops_line']) > 20
                    || mb_strlen($row['station_code']) > 255 || mb_strlen($row['station_line']) > 20
                    || ! in_array($row['status'], ['mapped', 'review', 'choose_line'], true)
                    || $row['reason'] === '' || mb_strlen($row['reason']) > 500
                    || ($row['status'] === 'mapped' && ($row['station_code'] === '' || $row['station_line'] === ''))
                    || ($row['status'] === 'review' && ($row['station_code'] !== '' || $row['station_line'] !== ''))) {
                    throw new RuntimeException("Invalid mapping CSV row for OPS [{$row['ops_id']}]. Review rows must have empty target columns; mapped rows require a station code and line.");
                }
                if ($row['status'] === 'choose_line') {
                    $lines = explode('/', $row['station_line']);
                    $codes = $row['station_code'] !== '' ? explode(';', $row['station_code']) : null;
                    if (($codes !== null && (count($codes) !== count($lines) || in_array('', $codes, true) || count($codes) !== count(array_unique($codes))))
                        || $row['ops_line'] !== 'L-'.implode('/', array_unique($lines))
                        || count($lines) < 2 || in_array('', $lines, true) || ($codes === null && $lines !== array_unique($lines))) {
                        throw new RuntimeException("OPS {$row['ops_id']} requires the approved OPS lines and one station code per line, or an empty code for full-name matching.");
                    }
                }
                if (isset($ids[$row['ops_id']]) || isset($names[$name])) {
                    throw new RuntimeException('Duplicate OPS ID or normalized full station name in mapping CSV.');
                }
                $ids[$row['ops_id']] = $names[$name] = true;
                $rows[] = $row;
            }

            if ($rows === []) {
                throw new RuntimeException('Mapping CSV must contain at least one station.');
            }

            return $rows;
        } finally {
            fclose($file);
        }
    }
}
