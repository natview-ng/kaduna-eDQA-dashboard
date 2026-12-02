<?php

declare(strict_types=1);

namespace App\Domain\Ingestion\Actions;

use App\Domain\Facility\Import\MasterListImport;
use App\Domain\Reporting\Actions\RefreshRoundAggregates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Removes the demo data the old seeders and the mock sources made (D-106): the master list
 * (database/data/facilities.csv) is the only facility list, and the system holds real data only.
 *
 * Demo data is exactly:
 * - the synthetic facilities (code SYN-) and synthetic wards, with their source references;
 * - every assessment on a synthetic facility (its scores and item responses go with it);
 * - every submission read with a fictional contract form version (DEMO_FORM_VERSIONS: the mock
 *   ODK Central and KoboToolbox, the demo data issues) or behind a demo assessment, with its
 *   quarantined record and attachments;
 * - the rounds the seeder made (no administrator created them) left with no assessment and no
 *   quarantined record, with their plan rows and rescore runs.
 *
 * Real submissions (the real forms' versions), their assessments and quarantine, and every round
 * an administrator created are never touched. One transaction; one audit entry with the counts.
 */
final class PurgeDemoData
{
    /** The fictional form versions of the contract maps (config/edqa_field_maps.php), by source. */
    public const DEMO_FORM_VERSIONS = [
        'odk' => ['2026.1', '2025.2'],
        'kobo' => ['vKd26Q1aBcDeFgHiJkLmNo', 'vKd25Q4pQrStUvWxYzAbCd'],
    ];

    public function __construct(
        private readonly RefreshRoundAggregates $aggregates,
    ) {}

    /** @return array{facilities: int, wards: int, wards_recoded: int, assessments: int, submissions: int, quarantined_records: int, rounds: int} */
    public function plan(): array
    {
        return $this->run(write: false);
    }

    /** @return array{facilities: int, wards: int, wards_recoded: int, assessments: int, submissions: int, quarantined_records: int, rounds: int} */
    public function execute(): array
    {
        $counts = DB::transaction(fn (): array => $this->run(write: true));

        if (array_sum($counts) > 0) {
            $round = DB::table('rounds')->orderByDesc('id')->value('id');
            $this->aggregates->execute(is_numeric($round) ? (int) $round : 0);
        }

        return $counts;
    }

    /** @return array{facilities: int, wards: int, wards_recoded: int, assessments: int, submissions: int, quarantined_records: int, rounds: int} */
    private function run(bool $write): array
    {
        $synthetic = MasterListImport::SYNTHETIC_PREFIX.'%';
        $facilities = DB::table('facilities')->where('code', 'like', $synthetic)->pluck('id')->all();

        $submissions = DB::table('submissions as s')->join('submission_sources as src', 'src.id', '=', 's.source_id')
            ->where(function ($q): void {
                foreach (self::DEMO_FORM_VERSIONS as $source => $versions) {
                    $q->orWhere(fn ($w) => $w->where('src.key', $source)->whereIn('s.form_version', $versions));
                }
            })
            ->pluck('s.id')->all();
        $assessments = DB::table('assessments')
            ->where(fn ($q) => $q->whereIn('facility_id', $facilities)->orWhereIn('submission_id', $submissions))
            ->get(['id', 'submission_id']);
        $submissions = array_values(array_unique([...$submissions, ...$assessments->pluck('submission_id')->filter()->map(fn (mixed $id): int => (int) $id)->all()]));
        $assessmentIds = $assessments->pluck('id')->all();
        $quarantine = DB::table('quarantined_records')->whereIn('submission_id', $submissions)->pluck('id')->all();

        // Seeded rounds: no administrator created them, and nothing real is left in them.
        $createdByAdmin = DB::table('activity_log')->where('event', 'created')->where('subject_type', 'like', '%Round')->whereNotNull('causer_id')->pluck('subject_id')->all();
        $rounds = DB::table('rounds')->whereNotIn('id', $createdByAdmin)
            ->whereNotExists(fn ($q) => $q->from('assessments')->whereColumn('assessments.round_id', 'rounds.id')->whereNotIn('assessments.id', $assessmentIds))
            ->whereNotExists(fn ($q) => $q->from('quarantined_records')->whereColumn('quarantined_records.round_id', 'rounds.id')->whereNotIn('quarantined_records.id', $quarantine))
            ->pluck('id')->all();

        $realFacility = fn ($q) => $q->from('facilities')->whereColumn('facilities.ward_id', 'wards.id')->where('facilities.code', 'not like', $synthetic);
        $wards = DB::table('wards')->where('code', 'like', $synthetic)->whereNotExists($realFacility)->pluck('id')->all();
        // A synthetic ward the master-list import reused (same name, same LGA) keeps its real
        // facilities and takes the code SaveWard gives a new ward: {LGA}-{NAME}.
        $recode = DB::table('wards')->join('lgas', 'lgas.id', '=', 'wards.lga_id')->where('wards.code', 'like', $synthetic)
            ->whereExists($realFacility)->get(['wards.id', 'wards.name', 'lgas.code as lga']);

        $counts = [
            'facilities' => count($facilities), 'wards' => count($wards), 'wards_recoded' => $recode->count(), 'assessments' => count($assessmentIds),
            'submissions' => count($submissions), 'quarantined_records' => count($quarantine), 'rounds' => count($rounds),
        ];
        if (! $write || array_sum($counts) === 0) {
            return $counts;
        }

        foreach (array_chunk($assessmentIds, 1000) as $chunk) {
            DB::table('assessments')->whereIn('id', $chunk)->delete(); // scores and item responses cascade
        }
        foreach (array_chunk($submissions, 1000) as $chunk) {
            DB::table('quarantined_records')->whereIn('submission_id', $chunk)->delete();
            $this->deleteAttachments($chunk);
            DB::table('submissions')->whereIn('superseded_by_id', $chunk)->update(['superseded_by_id' => null]);
        }
        foreach (array_chunk($submissions, 1000) as $chunk) {
            DB::table('submissions')->whereIn('id', $chunk)->delete();
        }
        DB::table('plan_actions')->whereIn('round_id', $rounds)->delete();
        DB::table('rescore_runs')->whereIn('round_id', $rounds)->delete();
        DB::table('rounds')->whereIn('id', $rounds)->delete();
        DB::table('facility_source_refs')->whereIn('facility_id', $facilities)->delete();
        foreach (array_chunk($facilities, 1000) as $chunk) {
            DB::table('facilities')->whereIn('id', $chunk)->delete();
        }
        DB::table('wards')->whereIn('id', $wards)->delete();
        foreach ($recode as $ward) {
            DB::table('wards')->where('id', $ward->id)->update(['code' => mb_substr(strtoupper((string) $ward->lga).'-'.Str::upper(Str::slug((string) $ward->name, '')), 0, 40)]);
        }

        activity()->event('demo_purged')->withProperties([...$counts, 'source' => 'console'])->log('demo_purged');

        return $counts;
    }

    /** @param list<int> $submissionIds */
    private function deleteAttachments(array $submissionIds): void
    {
        $disk = Storage::disk((string) config('edqa.odk.attachments.disk', 'odk'));
        foreach (DB::table('submission_attachments')->whereIn('submission_id', $submissionIds)->whereNotNull('path')->pluck('path') as $path) {
            $disk->delete((string) $path);
        }
        DB::table('submission_attachments')->whereIn('submission_id', $submissionIds)->delete();
    }
}
