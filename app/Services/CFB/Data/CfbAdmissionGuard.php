<?php

namespace App\Services\CFB\Data;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Stop well below the 28,145,345,960 bytes reported during the Dec 25 incident. */
final class CfbAdmissionGuard
{
    public const STOP_BYTES = 27550000000;

    public function check(int $usedBytes, int $sampleTime, int $previousBytes): array
    {
        $this->checkSample($usedBytes, $sampleTime, $previousBytes, time());
        $db = DB::connection();
        $row = $db->selectOne("select @@global.read_only ro, @@global.super_read_only sro,
           (select sum(allocated_size) from information_schema.innodb_tablespaces) allocated,
           (select count(*) from performance_schema.error_log where logged>now()-interval 1 hour and
            (data like '%disk is full%' or data like '%No space left on device%')) failures");
        if (! $row || $row->ro || $row->sro || $row->failures || ! $row->allocated || $row->allocated >= 26900000000) {
            throw new RuntimeException('MySQL admission hold.');
        }

        return ['cloud_used_bytes' => $usedBytes, 'sample_time' => $sampleTime, 'allocated_bytes' => (int) $row->allocated];
    }

    public function checkSample(int $usedBytes, int $sampleTime, int $previousBytes, int $now): void
    {
        if ($sampleTime > $now + 10 || $sampleTime < $now - 300 || $usedBytes <= 0 || $previousBytes <= 0 || max($previousBytes, $usedBytes) >= self::STOP_BYTES || $usedBytes - $previousBytes >= 80000000) {
            throw new RuntimeException('Storage telemetry missing, stale, high or rising too fast.');
        }
    }
}
