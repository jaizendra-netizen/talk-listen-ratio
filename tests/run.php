<?php
declare(strict_types=1);
require __DIR__ . '/../src/TalkListenRatio.php';
use OneGTMLab\TalkListenRatio\TalkListenRatio as T;

$fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }
function parseError(string $csv): string { try { T::parseCsv($csv); } catch (InvalidArgumentException $e) { return $e->getMessage(); } return ''; }
function call(string $csv, string $label = 'rep', float $min = 35.0, float $max = 65.0): array { return T::analyze(T::parseCsv($csv), $label, $min, $max); }
$H = "call_id,speaker,seconds\n";

// The sample file, hand-checked (17 rows, 6 calls, defaults min 35, max 65):
//  call-1: rep 60 + 60 = 120, others 50 + 30 = 80, total 200, share 120/200 = 60.0, 4 segments, longest rep 60, within
//  call-2: rep 30, others 70, total 100, share 30.0, 3 segments, longest rep 30, below min
//  call-3: rep 45 + 25 = 70, others 30, total 100, share 70.0, 3 segments, longest rep 45, above max
//  call-4: rep 50.5, others 49.5, total 100, share 50.5, 2 segments, longest 50.5, within
//  call-5: no rep rows, others 90 + 10 = 100, share 0.0, 2 segments, longest rep 0, below min
//  call-6: rep 60 + 40 = 100, others 50, total 150, share 100/150 = 66.666..., shown 66.7, above max
//  order by share desc: call-3, call-6, call-1, call-4, call-2, call-5
//  summary: above 2 (call-3, call-6), below 2 (call-2, call-5), within 2 (call-1, call-4)
//  overall: rep 120+30+70+50.5+0+100 = 370.5 of 750 = 49.4 (49.4 exactly)
//  median: ascending 0, 30, 50.5, 60, 66.67, 70; six values, mean of 3rd and 4th = (50.5 + 60) / 2 = 55.25 -> 55.3
//  p90: ceil(0.9 * 6) = 6th smallest = 70.0
$res = call((string) file_get_contents(__DIR__ . '/../sample.csv'));
$c = $res['calls'];
check('sample: 17 rows, 6 calls', $res['rows'] === 17 && count($c) === 6);
check('sample: sorted by rep share desc', array_column($c, 'call_id') === ['call-3', 'call-6', 'call-1', 'call-4', 'call-2', 'call-5']);
check('call-1: 120 / 80 / 200, 60.0%, 4 segments, longest 60, within (speaker "Rep" counts as rep)',
    $c[2]['rep'] === 120.0 && $c[2]['others'] === 80.0 && $c[2]['total'] === 200.0 && T::pct($c[2]['share']) === '60.0%' && $c[2]['segments'] === 4 && $c[2]['longest_rep'] === 60.0 && $c[2]['flag'] === 'within');
check('call-2: 30.0%, below min', T::pct($c[4]['share']) === '30.0%' && $c[4]['flag'] === 'rep below min' && $c[4]['longest_rep'] === 30.0);
check('call-3: 70 of 100, longest 45, above max', $c[0]['rep'] === 70.0 && T::pct($c[0]['share']) === '70.0%' && $c[0]['longest_rep'] === 45.0 && $c[0]['flag'] === 'rep above max');
check('call-4: 50.5%, longest 50.5', T::pct($c[3]['share']) === '50.5%' && $c[3]['longest_rep'] === 50.5 && $c[3]['flag'] === 'within');
check('call-5: no rep rows, share 0.0%, longest 0, below min', $c[5]['rep'] === 0.0 && T::pct($c[5]['share']) === '0.0%' && $c[5]['longest_rep'] === 0.0 && $c[5]['flag'] === 'rep below min');
check('call-6: 100/150 shown as 66.7%, above max', T::pct($c[1]['share']) === '66.7%' && $c[1]['flag'] === 'rep above max');
check('summary: above 2, below 2, within 2', $res['above'] === 2 && $res['below'] === 2 && $res['within'] === 2 && $res['no_share'] === 0);
check('overall rep share 49.4% (370.5 of 750)', T::pct($res['overall']) === '49.4%');
check('median of six shares is 55.3% (55.25 rounds half away from zero)', T::pct($res['median']) === '55.3%');
check('p90 of six shares is the 6th smallest, 70.0%', T::pct($res['p90']) === '70.0%');

// Odd count, p90 by nearest rank on 10 and 11 values.
$odd = call($H . "a,rep,10\na,x,90\nb,rep,50\nb,x,50\nc,rep,90\nc,x,10\n");   // shares 10, 50, 90
check('odd count: median is the middle share (50.0%)', T::pct($odd['median']) === '50.0%');
check('p90 of three shares: ceil(2.7) = 3rd = 90.0%', T::pct($odd['p90']) === '90.0%');
$ten = $H;
for ($i = 1; $i <= 10; $i++) { $ten .= "k$i,rep,$i\nk$i,x," . (100 - $i) . "\n"; }               // shares 1..10
$t = call($ten);
check('p90 of ten shares: ceil(9) = 9th smallest = 9.0%', T::pct($t['p90']) === '9.0%');
check('median of ten shares: (5 + 6) / 2 = 5.5%', T::pct($t['median']) === '5.5%');
$eleven = $H;
for ($i = 1; $i <= 11; $i++) { $eleven .= "k$i,rep,$i\nk$i,x," . (100 - $i) . "\n"; }
check('p90 of eleven shares: ceil(9.9) = 10th smallest = 10.0%', T::pct(call($eleven)['p90']) === '10.0%');

// Matching rules: trimmed, case-insensitive; first spelling shown; custom rep label.
$m = call($H . " Call-A ,  REP ,10\ncall-a,rep,10\nCALL-A,agent,20\n");
check('call ids merge trimmed and case-insensitive, first spelling shown', count($m['calls']) === 1 && $m['calls'][0]['call_id'] === 'Call-A' && $m['calls'][0]['segments'] === 3);
check('rep 20 of 40 = 50.0%', T::pct($m['calls'][0]['share']) === '50.0%');
$lab = call($H . "a,agent,30\na,prospect,70\n", ' Agent ');
check('--rep-label agent: 30 of 100 = 30.0%, below min', T::pct($lab['calls'][0]['share']) === '30.0%' && $lab['calls'][0]['flag'] === 'rep below min');
check('with the default label "rep", the same file has no rep time', T::pct(call($H . "a,agent,30\na,prospect,70\n")['calls'][0]['share']) === '0.0%');

// Thresholds: exactly on the edge is within; custom edges; zero-second calls have no share.
check('share exactly 35 and exactly 65 are within', call($H . "a,rep,35\na,x,65\nb,rep,65\nb,x,35\n")['within'] === 2);
$custom = call($H . "a,rep,50\na,x,50\n", 'rep', 10.0, 40.0);
check('custom max 40: 50.0% is above max', $custom['calls'][0]['flag'] === 'rep above max');
$zero = call($H . "a,rep,0\na,x,0\nb,rep,10\nb,x,10\n");
check('call with 0 total seconds: share n/a, flag "no share", not counted above/below/within', $zero['no_share'] === 1 && $zero['within'] === 1 && T::pct($zero['calls'][1]['share']) === 'n/a' && $zero['calls'][1]['flag'] === 'no share');
check('median and p90 skip calls without a share', T::pct($zero['median']) === '50.0%' && T::pct($zero['p90']) === '50.0%');
$allzero = call($H . "a,rep,0\n");
check('all zero: overall, median and p90 are n/a', T::pct($allzero['overall']) === 'n/a' && T::pct($allzero['median']) === 'n/a' && T::pct($allzero['p90']) === 'n/a');
check('ties on share sort by call id', array_column(call($H . "b,rep,50\nb,x,50\na,rep,50\na,x,50\n")['calls'], 'call_id') === ['a', 'b']);

// Rounding: half away from zero at 1 decimal (12.25 is exact in binary).
check('pct rounds 12.25 to 12.3', T::pct(12.25) === '12.3%');
check('pct rounds 0.05 up to 0.1', T::pct(0.05) === '0.1%');

// Parsing: quoting, CRLF, BOM, any column order, extra columns, blank lines.
$q = T::parseCsv("\xEF\xBB\xBFSeconds,Speaker,CALL_ID,note\r\n12.5,\"rep\",\"c,1\",hello\r\n\r\n7.5,other,\"c,1\",\"say \"\"hi\"\"\"\r\n");
check('BOM, CRLF, quoted comma, any order, extra column and blank line', count($q) === 2 && $q[0]['call_id'] === 'c,1' && $q[0]['seconds'] === 12.5 && $q[1]['speaker'] === 'other');
check('rows are numbered from 1 after the header', $q[0]['row'] === 1 && $q[1]['row'] === 2);

// Errors name the row.
check('negative seconds names the row', parseError($H . "c1,rep,5\nc2,rep,-3\n") === "row 2 (call c2): negative seconds '-3'");
check('bad seconds names the row', parseError($H . "c1,rep,abc\n") === "row 1 (call c1): bad seconds 'abc', use a plain number such as 45 or 50.5");
check('empty seconds is rejected', parseError($H . "c1,rep,\n") === "row 1 (call c1): bad seconds '', use a plain number such as 45 or 50.5");
check('exponent form is rejected', parseError($H . "c1,rep,1e3\n") === "row 1 (call c1): bad seconds '1e3', use a plain number such as 45 or 50.5");
check('empty speaker', parseError($H . "c1,,5\n") === 'row 1 (call c1): speaker is empty');
check('empty call_id', parseError($H . ",rep,5\n") === 'row 1: call_id is empty');
check('missing columns listed', parseError("call_id,speaker\nc1,rep\n") === 'missing column(s): seconds');
check('wrong cell count', parseError($H . "c1,rep\n") === 'row 1: expected 3 cells, found 2');
check('empty file', parseError('') === 'the file is empty');
check('header only', parseError($H) === 'the file has a header but no rows');

// Option values.
check('shares 0, 35, 12.5 and 100 ok', T::parseShare('--min-rep-share', '0') === 0.0 && T::parseShare('--min-rep-share', '12.5') === 12.5 && T::parseShare('--max-rep-share', '100') === 100.0);
foreach (['-1', '101', 'abc', '', '50%', '100.5'] as $bad) {
    $msg = '';
    try { T::parseShare('--max-rep-share', $bad); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
    check("share '$bad' rejected", $msg === "bad --max-rep-share '$bad', use a number from 0 to 100");
}
$msg = '';
try { T::analyze(T::parseCsv($H . "a,rep,1\n"), 'rep', 70.0, 60.0); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
check('min above max is rejected', $msg === '--min-rep-share 70 is above --max-rep-share 60');
$msg = '';
try { T::parseRepLabel('  '); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
check('blank --rep-label is rejected', $msg === 'bad --rep-label, it must not be blank');

// CLI.
$bin = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/talk-listen-ratio');
$sample = escapeshellarg(__DIR__ . '/../sample.csv');
exec($bin . ' ' . $sample . ' --min-rep-share 35 --max-rep-share 65 2>&1', $out, $code);
check('CLI exits 0 on the sample', $code === 0 && $out[0] === 'rows read: 17, calls: 6, rep label: rep (set by you), min rep share: 35% (set by you), max rep share: 65% (set by you)'
    && $out[1] === 'call-3: rep 70 s, others 30 s, total 100 s, rep share 70.0%, segments 3, longest rep segment 45 s, rep above max'
    && $out[8] === 'overall rep share (sum of seconds): 49.4%, median per-call rep share: 55.3%, p90 per-call rep share: 70.0%');
exec($bin . ' --max-rep-share=40 --rep-label=Rep ' . $sample . ' 2>&1', $outB, $codeB);
check('CLI accepts --opt=value before the file', $codeB === 0 && str_contains($outB[0], 'max rep share: 40%') && str_ends_with($outB[7], 'rep above max 4, rep below min 2, within 0'));
exec($bin . ' ' . $sample . ' --min-rep-share 70 2>&1', $out2, $code2);
check('CLI exits 1 when min is above max', $code2 === 1 && $out2 === ['error: --min-rep-share 70 is above --max-rep-share 65']);
exec($bin . ' ' . $sample . ' --max-rep-share 150 2>&1', $out2b, $code2b);
check('CLI exits 1 on a share out of range', $code2b === 1 && $out2b === ["error: bad --max-rep-share '150', use a number from 0 to 100"]);
$tmp = tempnam(sys_get_temp_dir(), 'tlr');
file_put_contents($tmp, $H . "c1,rep,-2\n");
exec($bin . ' ' . escapeshellarg($tmp) . ' 2>&1', $out3, $code3);
check('CLI exits 1 on negative seconds and names the row', $code3 === 1 && $out3 === ["error: row 1 (call c1): negative seconds '-2'"]);
unlink($tmp);
exec($bin . ' /no/such/file.csv 2>&1', $out4, $code4);
check('CLI exits 2 on a missing file', $code4 === 2 && $out4 === ['error: cannot read /no/such/file.csv']);
exec($bin . ' 2>&1', $out5, $code5);
check('CLI exits 2 with usage when no file is given', $code5 === 2 && str_starts_with($out5[0], 'usage:'));
exec($bin . ' ' . $sample . ' --bogus 2>&1', $out6, $code6);
check('CLI exits 2 on an unknown option', $code6 === 2 && $out6 === ['error: unknown option --bogus']);
exit($fail ? 1 : 0);
