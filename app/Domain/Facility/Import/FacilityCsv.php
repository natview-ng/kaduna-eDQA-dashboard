<?php

declare(strict_types=1);

namespace App\Domain\Facility\Import;

use App\Domain\Facility\Enums\FacilityLevel;
use App\Domain\Facility\Enums\Ownership;
use App\Domain\Facility\Models\Lga;
use RuntimeException;

/**
 * The facility master list the app ships, database/data/facilities.csv, with the header
 * `code,name,lga,ward,level,ownership`. Reference data, not assessment data (hard rule 1, D-19).
 * Codes are written in the file, so they never change between deploys; a new facility is a new
 * row with the next free code in its LGA.
 *
 * An unknown LGA, a blank, a level or ownership not allowed, or a code twice refuses the whole
 * file, every problem with its line. The rows it returns are MasterListImport's, which diffs and
 * applies them.
 */
final class FacilityCsv
{
    private const HEADER = ['code', 'name', 'lga', 'ward', 'level', 'ownership'];

    /**
     * @return array{rows: list<array{sheet: string, line: int, code: string, name: string, lga_id: int, lga: string, ward: string, level: string, ownership: string}>, problems: list<string>}
     *
     * @throws RuntimeException when the file is missing or its header is wrong
     */
    public function read(string $path): array
    {
        $file = basename($path);
        $handle = is_file($path) ? fopen($path, 'r') : false;
        if ($handle === false) {
            throw new RuntimeException((string) __('facilities.import.no_file', ['file' => $path]));
        }
        $header = fgetcsv($handle, escape: '\\');
        if (! is_array($header) || array_map(fn (mixed $h): string => strtolower(trim((string) $h)), $header) !== self::HEADER) {
            fclose($handle);
            throw new RuntimeException((string) __('facilities.import.csv_header', ['file' => $file, 'header' => implode(',', self::HEADER)]));
        }

        $lgas = [];
        foreach (Lga::query()->get(['id', 'name']) as $lga) {
            $lgas[mb_strtolower($lga->name)] = ['id' => $lga->id, 'name' => $lga->name];
        }

        $rows = [];
        $problems = [];
        $codes = [];
        for ($line = 2; ($cells = fgetcsv($handle, escape: '\\')) !== false; $line++) {
            if ($cells === [null]) {
                continue; // a blank line
            }
            [$code, $name, $lgaName, $ward, $level, $ownership] = array_map(
                fn (mixed $v): string => trim((string) preg_replace('/\s+/u', ' ', (string) $v)),
                array_pad($cells, 6, ''),
            );
            $problem = fn (string $key, array $replace = []): string => (string) __('facilities.import.line', ['sheet' => $file, 'line' => $line, 'problem' => __("facilities.import.{$key}", $replace)]);

            $lga = $lgas[mb_strtolower($lgaName)] ?? null;
            $key = mb_strtoupper($code);
            $error = match (true) {
                $code === '' => $problem('no_code'),
                $name === '' => $problem('no_name'),
                $ward === '' => $problem('no_ward'),
                isset($codes[$key]) => $problem('code_twice', ['code' => $code, 'other' => $codes[$key]]),
                FacilityLevel::tryFrom(mb_strtolower($level)) === null => $problem('bad_level', ['level' => $level]),
                Ownership::tryFrom(mb_strtolower($ownership)) === null => $problem('bad_ownership', ['ownership' => $ownership]),
                default => null,
            };
            if ($error !== null) {
                $problems[] = $error;

                continue;
            }
            if ($lga === null) {
                $problems[] = $problem('unknown_lga', ['lga' => $lgaName]);

                continue;
            }
            $codes[$key] = $line;
            $rows[] = [
                'sheet' => $file, 'line' => $line, 'code' => $code, 'name' => $name, 'lga_id' => $lga['id'], 'lga' => $lga['name'],
                'ward' => $ward, 'level' => mb_strtolower($level), 'ownership' => mb_strtolower($ownership),
            ];
        }
        fclose($handle);

        return ['rows' => $problems === [] ? $rows : [], 'problems' => $problems];
    }
}
