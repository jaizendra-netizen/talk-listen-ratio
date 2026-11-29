<?php
declare(strict_types=1);

namespace OneGTMLab\TalkListenRatio;

use InvalidArgumentException;

/**
 * Adds up the seconds you give per call and speaker and shows the rep's share of the talk time.
 *
 * Input rows: call_id, speaker (a label), seconds (a non-negative number: how long that speaker
 * talked in one segment). The speaker whose label equals the rep label is the rep; every other
 * label counts as "others". Labels and call ids are compared trimmed and without regard to case;
 * the first spelling seen is shown. Percentages are rounded to 1 decimal, half away from zero.
 * The tool reads no transcript or audio and does not say what a good ratio is.
 */
final class TalkListenRatio
{
    public const COLUMNS = ['call_id', 'speaker', 'seconds'];

    /**
     * @return list<array{row:int,call_id:string,speaker:string,seconds:float}>
     */
    public static function parseCsv(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $fh = fopen('php://memory', 'r+');
        fwrite($fh, $text);
        rewind($fh);

        $header = null;
        $rows = [];
        $n = 0;
        while (($cells = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($cells === [null] || self::allBlank($cells)) {
                continue;
            }
            $cells = array_map(static fn($c) => trim((string) $c), $cells);
            if ($header === null) {
                $header = array_map('strtolower', $cells);
                $missing = array_values(array_diff(self::COLUMNS, $header));
                if ($missing) {
                    fclose($fh);
                    throw new InvalidArgumentException('missing column(s): ' . implode(', ', $missing));
                }
                continue;
            }
            $n++;
            $r = [];
            try {
                if (count($cells) !== count($header)) {
                    throw new InvalidArgumentException('expected ' . count($header) . ' cells, found ' . count($cells));
                }
                $r = array_combine($header, $cells);
                if ($r['call_id'] === '') {
                    throw new InvalidArgumentException('call_id is empty');
                }
                if ($r['speaker'] === '') {
                    throw new InvalidArgumentException('speaker is empty');
                }
                $seconds = self::parseSeconds($r['seconds']);
            } catch (InvalidArgumentException $e) {
                fclose($fh);
                $who = isset($r['call_id']) && $r['call_id'] !== '' ? ' (call ' . $r['call_id'] . ')' : '';
                throw new InvalidArgumentException("row $n$who: " . $e->getMessage());
            }
            $rows[] = ['row' => $n, 'call_id' => $r['call_id'], 'speaker' => $r['speaker'], 'seconds' => $seconds];
        }
        fclose($fh);
        if ($header === null) {
            throw new InvalidArgumentException('the file is empty');
        }
        if (!$rows) {
            throw new InvalidArgumentException('the file has a header but no rows');
        }
        return $rows;
    }

    /** A non-negative plain number such as 45 or 50.5 (no sign, no exponent). */
    public static function parseSeconds(string $v): float
    {
        if (preg_match('/^-\d/', $v)) {
            throw new InvalidArgumentException("negative seconds '$v'");
        }
        if (!preg_match('/^\d{1,12}(\.\d{1,6})?$/', $v)) {
            throw new InvalidArgumentException("bad seconds '$v', use a plain number such as 45 or 50.5");
        }
        return (float) $v;
    }

    /** Parses a share option (0 to 100). */
    public static function parseShare(string $name, string $v): float
    {
        if (!preg_match('/^\d{1,3}(\.\d{1,4})?$/', $v) || (float) $v > 100.0) {
            throw new InvalidArgumentException("bad $name '$v', use a number from 0 to 100");
        }
        return (float) $v;
    }

    /** Parses --rep-label: any text that is not blank. */
    public static function parseRepLabel(string $v): string
    {
        if (trim($v) === '') {
            throw new InvalidArgumentException('bad --rep-label, it must not be blank');
        }
        return trim($v);
    }

    /**
     * @param list<array{row:int,call_id:string,speaker:string,seconds:float}> $rows
     * @return array<string,mixed>
     */
    public static function analyze(array $rows, string $repLabel = 'rep', float $minShare = 35.0, float $maxShare = 65.0): array
    {
        if ($minShare > $maxShare) {
            throw new InvalidArgumentException('--min-rep-share ' . self::num($minShare) . ' is above --max-rep-share ' . self::num($maxShare));
        }
        $rep = strtolower(trim($repLabel));
        $by = [];
        foreach ($rows as $r) {
            $key = strtolower($r['call_id']);
            if (!isset($by[$key])) {
                $by[$key] = ['call_id' => $r['call_id'], 'rep' => 0.0, 'others' => 0.0, 'segments' => 0, 'longest_rep' => 0.0];
            }
            $by[$key]['segments']++;
            if (strtolower($r['speaker']) === $rep) {
                $by[$key]['rep'] += $r['seconds'];
                $by[$key]['longest_rep'] = max($by[$key]['longest_rep'], $r['seconds']);
            } else {
                $by[$key]['others'] += $r['seconds'];
            }
        }
        $calls = [];
        $above = $below = $within = $noShare = 0;
        $sumRep = $sumTotal = 0.0;
        $shares = [];
        foreach ($by as $c) {
            $c['total'] = $c['rep'] + $c['others'];
            $sumRep += $c['rep'];
            $sumTotal += $c['total'];
            if ($c['total'] > 0.0) {
                $c['share'] = 100.0 * $c['rep'] / $c['total'];
                $shares[] = $c['share'];
                if ($c['share'] > $maxShare) {
                    $c['flag'] = 'rep above max';
                    $above++;
                } elseif ($c['share'] < $minShare) {
                    $c['flag'] = 'rep below min';
                    $below++;
                } else {
                    $c['flag'] = 'within';
                    $within++;
                }
            } else {
                $c['share'] = null;
                $c['flag'] = 'no share';
                $noShare++;
            }
            $calls[] = $c;
        }
        usort($calls, static function ($a, $b) {
            if ($a['share'] === null || $b['share'] === null) {
                if ($a['share'] === $b['share']) {
                    return strcmp(strtolower($a['call_id']), strtolower($b['call_id']));
                }
                return $a['share'] === null ? 1 : -1;
            }
            return [$b['share'], strtolower($a['call_id'])] <=> [$a['share'], strtolower($b['call_id'])];
        });
        sort($shares);
        $k = count($shares);
        $median = null;
        $p90 = null;
        if ($k > 0) {
            $median = $k % 2 === 1 ? $shares[intdiv($k, 2)] : ($shares[$k / 2 - 1] + $shares[$k / 2]) / 2;
            $p90 = $shares[intdiv(9 * $k + 9, 10) - 1];
        }
        return [
            'rows' => count($rows),
            'rep_label' => trim($repLabel),
            'min_share' => $minShare,
            'max_share' => $maxShare,
            'calls' => $calls,
            'above' => $above,
            'below' => $below,
            'within' => $within,
            'no_share' => $noShare,
            'overall' => $sumTotal > 0.0 ? 100.0 * $sumRep / $sumTotal : null,
            'median' => $median,
            'p90' => $p90,
        ];
    }

    /** One decimal, half away from zero. */
    public static function pct(?float $v): string
    {
        return $v === null ? 'n/a' : sprintf('%.1f%%', round($v, 1, PHP_ROUND_HALF_UP));
    }

    /** A number with up to 4 decimals, trailing zeros removed. */
    public static function num(float $v): string
    {
        $s = sprintf('%.4F', $v);
        return rtrim(rtrim($s, '0'), '.');
    }

    /** @param array<string,mixed> $res */
    public static function render(array $res): string
    {
        $o = 'rows read: ' . $res['rows'] . ', calls: ' . count($res['calls'])
            . ', rep label: ' . $res['rep_label'] . ' (set by you), min rep share: ' . self::num($res['min_share'])
            . '% (set by you), max rep share: ' . self::num($res['max_share']) . "% (set by you)\n";
        foreach ($res['calls'] as $c) {
            $o .= sprintf(
                "%s: rep %s s, others %s s, total %s s, rep share %s, segments %d, longest rep segment %s s, %s\n",
                $c['call_id'], self::num($c['rep']), self::num($c['others']), self::num($c['total']),
                self::pct($c['share']), $c['segments'], self::num($c['longest_rep']), $c['flag']
            );
        }
        $o .= 'summary: calls ' . count($res['calls']) . ', rep above max ' . $res['above'] . ', rep below min ' . $res['below']
            . ', within ' . $res['within'] . ($res['no_share'] > 0 ? ', no share (0 seconds) ' . $res['no_share'] : '') . "\n";
        $o .= 'overall rep share (sum of seconds): ' . self::pct($res['overall'])
            . ', median per-call rep share: ' . self::pct($res['median'])
            . ', p90 per-call rep share: ' . self::pct($res['p90']) . "\n";
        return $o;
    }

    /** @param list<string|null> $cells */
    private static function allBlank(array $cells): bool
    {
        foreach ($cells as $c) {
            if (trim((string) $c) !== '') {
                return false;
            }
        }
        return true;
    }
}
