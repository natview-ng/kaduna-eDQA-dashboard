<?php

declare(strict_types=1);

namespace App\Domain\Facility\Import;

use App\Domain\Facility\Models\Facility;
use App\Domain\Facility\Models\Lga;
use RuntimeException;

/**
 * The client's plain facility list (e.g. "List of All HFs PHCs and HCs.xlsx"): one row per
 * facility with its LGA, ward and name, and no code, level or ownership. Reference data, not
 * assessment data (hard rule 1, D-19); console only.
 *
 * The first sheet is read; its header names the columns (LGA…, Ward…, and one naming the
 * facility). Level and ownership come from the command, the same for every row. Codes are
 * assigned here, KD-{LGA code}-{NNNN}: a facility already on the master list in the same LGA under
 * the same name (any case or spacing) keeps its code, and a new one takes the next free number in
 * its LGA, so codes never move between imports. An unknown LGA, a blank ward or name, or a
 * facility listed twice in one LGA refuses the whole file, every problem with its line.
 *
 * The rows it returns are MasterListImport's, which diffs and applies them (wards created, upsert
 * by code, synthetic list deactivated, every change audited).
 */
final class FacilityListImport
{
    /**
     * @return array{rows: list<array{sheet: string, line: int, code: string, name: string, lga_id: int, lga: string, ward: string, level: string, ownership: string}>, problems: list<string>, skipped: int}
     */
    public function read(string $path, string $level, string $ownership): array
    {
        $book = XlsxSheets::open($path);
        $sheet = $book->names()[0] ?? throw new RuntimeException((string) __('facilities.import.list_no_sheet'));
        $lines = $book->rows($sheet);
        $header = array_shift($lines);
        $col = $this->columns($sheet, $header['cells'] ?? []);

        $lgas = [];
        foreach (Lga::query()->get(['id', 'name', 'code']) as $lga) {
            $lgas[mb_strtolower($lga->name)] = ['id' => $lga->id, 'name' => $lga->name, 'code' => $lga->code];
        }

        $problems = [];
        $parsed = [];
        $seen = [];
        foreach ($lines as $line) {
            $cell = fn (string $key): string => self::clean((string) ($line['cells'][$col[$key]] ?? ''));
            [$lgaName, $ward, $name] = [$cell('lga'), $cell('ward'), $cell('name')];
            $problem = fn (string $key, array $replace = []): string => (string) __('facilities.import.line', ['sheet' => $sheet, 'line' => $line['line'], 'problem' => __("facilities.import.{$key}", $replace)]);

            $lga = $lgas[mb_strtolower($lgaName)] ?? null;
            if ($lga === null) {
                $problems[] = $problem('unknown_lga', ['lga' => $lgaName]);

                continue;
            }
            if ($ward === '' || $name === '') {
                $problems[] = $problem($ward === '' ? 'no_ward' : 'no_name');

                continue;
            }

            $key = $lga['id'].'|'.mb_strtolower($name);
            if (isset($seen[$key])) {
                $problems[] = $problem('listed_twice', ['lga' => $lga['name'], 'other' => $seen[$key]]);

                continue;
            }
            $seen[$key] = $line['line'];
            $parsed[] = ['sheet' => $sheet, 'line' => $line['line'], 'key' => $key, 'name' => $name, 'lga' => $lga, 'ward' => $ward];
        }

        if ($problems !== []) {
            return ['rows' => [], 'problems' => $problems, 'skipped' => 0];
        }

        return ['rows' => $this->withCodes($parsed, $level, $ownership), 'problems' => [], 'skipped' => 0];
    }

    /**
     * Existing facilities keep their code; new ones take the next free number in their LGA.
     *
     * @param  list<array{sheet: string, line: int, key: string, name: string, lga: array{id: int, name: string, code: string}, ward: string}>  $parsed
     * @return list<array{sheet: string, line: int, code: string, name: string, lga_id: int, lga: string, ward: string, level: string, ownership: string}>
     */
    private function withCodes(array $parsed, string $level, string $ownership): array
    {
        $existing = [];
        $used = [];
        $facilities = Facility::query()->where('code', 'not like', MasterListImport::SYNTHETIC_PREFIX.'%')->get(['code', 'name', 'lga_id']);
        foreach ($facilities as $facility) {
            $existing[$facility->lga_id.'|'.mb_strtolower(self::clean($facility->name))] = $facility->code;
            $used[mb_strtoupper($facility->code)] = true;
        }

        $next = [];
        $rows = [];
        foreach ($parsed as $row) {
            $code = $existing[$row['key']] ?? null;
            if ($code === null) {
                $prefix = 'KD-'.$row['lga']['code'].'-';
                $n = $next[$prefix] ?? 1;
                while (isset($used[mb_strtoupper($prefix.sprintf('%04d', $n))])) {
                    $n++;
                }
                $code = $prefix.sprintf('%04d', $n);
                $used[mb_strtoupper($code)] = true;
                $next[$prefix] = $n + 1;
            }
            $rows[] = [
                'sheet' => $row['sheet'], 'line' => $row['line'], 'code' => $code, 'name' => $row['name'],
                'lga_id' => $row['lga']['id'], 'lga' => $row['lga']['name'], 'ward' => $row['ward'],
                'level' => $level, 'ownership' => $ownership,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<int, string>  $header
     * @return array{lga: int, ward: int, name: int}
     */
    private function columns(string $sheet, array $header): array
    {
        $found = [];
        foreach ($header as $index => $title) {
            $t = mb_strtolower(trim($title));
            match (true) {
                ! isset($found['lga']) && str_starts_with($t, 'lga') => $found['lga'] = $index,
                ! isset($found['ward']) && str_starts_with($t, 'ward') => $found['ward'] = $index,
                ! isset($found['name']) && (str_contains($t, 'facilit') || str_contains($t, 'name')) => $found['name'] = $index,
                default => null,
            };
        }
        foreach (['lga' => 'LGA', 'ward' => 'Ward', 'name' => 'facility name'] as $key => $label) {
            if (! isset($found[$key])) {
                throw new RuntimeException((string) __('facilities.import.list_no_column', ['sheet' => $sheet, 'column' => $label]));
            }
        }

        /** @var array{lga: int, ward: int, name: int} $found */
        return $found;
    }

    /** Trimmed, with runs of spaces made one. */
    private static function clean(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
