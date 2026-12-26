<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/app/PlanBreakEven.php';

$userId = $auth->requireLogin();
$instances = $auth->instancesForUser($userId);
$instanceId = (int) ($_GET['instance_id'] ?? ($instances[0]['id'] ?? 0));
if (!$instanceId || !$auth->hasInstanceAccess($userId, $instanceId)) {
    http_response_code(403);
    exit('Acesso negado.');
}

$planError = null;
$data = null;
try {
    $planPdo = new PDO(
        'mysql:host=' . ($config['db_host'] ?? '127.0.0.1') . ';dbname=plan_financeiro;charset=utf8mb4',
        $config['db_user'] ?? 'root',
        $config['db_pass'] ?? '',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
    $data = pbe_compute($planPdo);
} catch (Throwable $e) {
    $planError = $e->getMessage();
}

if ($data !== null) {
    $fx = $data['fixed'];
    $recent = $data['periods']['recent'];

    $monthNames = [
        '01' => 'Janeiro', '02' => 'Fevereiro', '03' => 'Março',
        '04' => 'Abril', '05' => 'Maio', '06' => 'Junho',
        '07' => 'Julho', '08' => 'Agosto', '09' => 'Setembro',
        '10' => 'Outubro', '11' => 'Novembro', '12' => 'Dezembro',
    ];
    $monthLabel = static function (string $ym) use ($monthNames, $data): string {
        $label = ($monthNames[substr($ym, 5, 2)] ?? substr($ym, 5, 2)) . '/' . substr($ym, 0, 4);
        $maxMonth = substr((string) $data['data_until'], 0, 7);
        if ($ym === $maxMonth) {
            $day = (int) substr((string) $data['data_until'], 8, 2);
            $daysInMonth = (int) date('t', strtotime($ym . '-01'));
            if ($day < $daysInMonth) {
                $label .= ' (até ' . str_pad((string) $day, 2, '0', STR_PAD_LEFT) . '/' . substr($ym, 5, 2) . ')';
            }
        }
        return $label;
    };

    $maxMonth = substr((string) $data['data_until'], 0, 7);
    $currentMonth = date('Y-m');
    if (!isset($data['monthly'][$currentMonth])) {
        $keys = array_keys($data['monthly']);
        $currentMonth = (string) end($keys);
    }
    $selectedMonth = (string) ($_GET['month'] ?? $currentMonth);
    if (!isset($data['monthly'][$selectedMonth])) {
        $selectedMonth = $currentMonth;
    }
    $month = $data['monthly'][$selectedMonth];
    $isPartial = $selectedMonth === $maxMonth
        && (int) substr((string) $data['data_until'], 8, 2) < (int) date('t', strtotime($maxMonth . '-01'));

    $monthIdx = array_search($selectedMonth, $data['month_order'], true);
    $prevMonth = ($monthIdx !== false && $monthIdx > 0) ? $data['month_order'][$monthIdx - 1] : null;
    $nextMonth = ($monthIdx !== false && $monthIdx < count($data['month_order']) - 1) ? $data['month_order'][$monthIdx + 1] : null;

    // Custos fixos de referência: puxa das regras recorrentes do Plan quando existe.
    $recurring = [];
    try {
        $stmtRec = $planPdo->query("SELECT description, amount FROM recurring_rules WHERE is_active = 1");
        if ($stmtRec) {
            foreach ($stmtRec->fetchAll(PDO::FETCH_ASSOC) as $rr) {
                $key = strtolower(trim((string) ($rr['description'] ?? '')));
                if ($key !== '') {
                    $recurring[$key] = (float) $rr['amount'];
                }
            }
        }
    } catch (Throwable) {
        $recurring = [];
    }
    $fixedReference = [
        ['name' => 'Aluguel do estúdio', 'value' => $recurring['aluguel estúdio'] ?? 1100.00],
        ['name' => 'Água (Sabesp)', 'value' => $recurring['sabesp'] ?? 163.96],
        ['name' => 'Luz do estúdio (Enel)', 'value' => $recurring['enel estúdio'] ?? 33.18],
        ['name' => 'Internet do estúdio', 'value' => $recurring['internet estudio'] ?? 99.99],
        ['name' => 'Contador / CNPJ', 'value' => 200.00],
    ];
    $fixedReferenceTotal = array_sum(array_column($fixedReference, 'value'));
    $adsMonth = (float) $month['ads'];
    $teamMonth = (float) $month['team'];
    $prolaboreRaw = $_GET['prolabore'] ?? null;
    $prolabore = ($prolaboreRaw !== null && is_numeric($prolaboreRaw))
        ? max(0.0, min(100000.0, (float) $prolaboreRaw))
        : (float) $fx['prolabore'];
    $fantasmas = (float) $fx['fantasmas'];
    $fixedMonthTotal = $fixedReferenceTotal + $adsMonth + $teamMonth;
    $totalNeededToCover = $fixedMonthTotal + $prolabore;
    $revenue = (float) $month['revenue'];
    $variable = (float) $month['variable'];
    $varRatio = $revenue > 0 ? $variable / $revenue : 0.0;
    $cmRatio = 1 - $varRatio;
    $beRevenue = $cmRatio > 0 ? $totalNeededToCover / $cmRatio : null;
    $ticket = (float) $recent['per_session']['ticket'];
    $beSessions = ($beRevenue !== null && $ticket > 0) ? $beRevenue / $ticket : null;
    $gap = $beRevenue !== null ? $revenue - $beRevenue : null;
    $resultAfterAll = $revenue - $variable - $totalNeededToCover;
    $pctBreakEven = ($beRevenue !== null && $beRevenue > 0) ? ($revenue / $beRevenue) * 100 : 0;

    // Transações do mês selecionado, já classificadas pelo helper
    $rowsMonth = array_values(array_filter($data['rows'], static fn(array $r): bool => $r['ym'] === $selectedMonth));
    $sortRows = static function (array $list): array {
        usort($list, static function (array $a, array $b): int {
            return [$b['date'], $b['id']] <=> [$a['date'], $a['id']];
        });
        return $list;
    };
    $sum = static fn(array $list): float => round(array_sum(array_column($list, 'amount')), 2);

    $signals = $sortRows(array_values(array_filter($rowsMonth, static fn(array $r): bool => $r['client_pix'] && abs($r['amount'] - 50) < 0.005)));
    $payments = $sortRows(array_values(array_filter($rowsMonth, static fn(array $r): bool => $r['client_pix'] && abs($r['amount'] - 50) >= 0.005)));
    $card = $sortRows(array_values(array_filter($rowsMonth, static fn(array $r): bool => $r['cielo'])));

    $artistRows = array_values(array_filter($rowsMonth, static fn(array $r): bool => $r['artist'] !== null));
    $artistsByName = [];
    foreach ($artistRows as $r) {
        $artistsByName[$r['artist']][] = $r;
    }
    ksort($artistsByName);

    $materialRows = array_values(array_filter($rowsMonth, static fn(array $r): bool => $r['store'] !== null || $r['material_pf'] !== null));
    $materialByName = [];
    foreach ($materialRows as $r) {
        $materialByName[$r['store'] ?? $r['material_pf']][] = $r;
    }
    ksort($materialByName);

    $adsRows = $sortRows(array_values(array_filter($rowsMonth, static function (array $r): bool {
        return $r['direction'] === 'debit' && (str_contains($r['dn'], 'FACEBOOK') || str_contains($r['dn'], 'GOOGLE'));
    })));
    $teamRows = $sortRows(array_values(array_filter($rowsMonth, static fn(array $r): bool => $r['team'] !== null)));

    $totalCosts = $variable + $totalNeededToCover;
    $totalEntries = $revenue;
    $sumSignals = $sum($signals);
    $sumPayments = $sum($payments);
    $sumCard = $sum($card);
    $sumArtists = $sum($artistRows);
    $sumMaterial = $sum($materialRows);
    $sumAds = $sum($adsRows);
    $sumTeam = $sum($teamRows);

    // Capacidade de pró-labore usando todos os meses registrados no extrato.
    $capacityRows = [];
    foreach ($data['rows'] as $r) {
        $ym = $r['ym'];
        if (!isset($capacityRows[$ym])) {
            $capacityRows[$ym] = ['revenue' => 0.0, 'variable' => 0.0, 'ads' => 0.0, 'team' => 0.0];
        }
        if ($r['client_pix'] || $r['cielo']) {
            $capacityRows[$ym]['revenue'] += $r['amount'];
        }
        if ($r['artist'] !== null || $r['material']) {
            $capacityRows[$ym]['variable'] += $r['amount'];
        }
        if ($r['team'] !== null) {
            $capacityRows[$ym]['team'] += $r['amount'];
        }
        if ($r['direction'] === 'debit' && (str_contains($r['dn'], 'FACEBOOK') || str_contains($r['dn'], 'GOOGLE'))) {
            $capacityRows[$ym]['ads'] += $r['amount'];
        }
    }
    ksort($capacityRows);
    $minDate = min(array_column($data['rows'], 'date'));
    $maxDate = (string) $data['data_until'];
    $minMonthKey = substr((string) $minDate, 0, 7);
    $maxMonthKey = substr($maxDate, 0, 7);
    $minDay = (int) substr((string) $minDate, 8, 2);
    $maxDay = (int) substr($maxDate, 8, 2);
    foreach ($capacityRows as &$c) {
        $c['fixed'] = round($fixedReferenceTotal + $c['ads'] + $c['team'], 2);
        $c['capacity'] = round($c['revenue'] - $c['variable'] - $c['fixed'], 2);
    }
    unset($c);
    foreach ($capacityRows as $ym => &$c) {
        $partial = false;
        if ($ym === $minMonthKey && $minDay > 1) {
            $partial = true;
        }
        if ($ym === $maxMonthKey && $maxDay < (int) date('t', strtotime($ym . '-01'))) {
            $partial = true;
        }
        $c['partial'] = $partial;
    }
    unset($c);
    $completeCapacity = array_filter($capacityRows, static fn(array $c): bool => !$c['partial']);
    $partialCapacity = array_filter($capacityRows, static fn(array $c): bool => $c['partial']);
    $completeKeys = array_keys($completeCapacity);
    $keys2026 = array_values(array_filter($completeKeys, static fn(string $ym): bool => str_starts_with($ym, '2026-')));
    $last6Keys = array_slice($completeKeys, -6);
    $capStats = static function (array $months) use ($capacityRows, $fantasmas): array {
        $vals = [];
        $min = null;
        $minMonth = null;
        $sum = 0.0;
        foreach ($months as $ym) {
            $v = (float) $capacityRows[$ym]['capacity'];
            $vals[] = $v;
            $sum += $v;
            if ($min === null || $v < $min) {
                $min = $v;
                $minMonth = $ym;
            }
        }
        sort($vals);
        $n = count($vals);
        $avg = $n > 0 ? $sum / $n : 0.0;
        $median = 0.0;
        if ($n > 0) {
            $mid = intdiv($n, 2);
            $median = $n % 2 === 0 ? (($vals[$mid - 1] + $vals[$mid]) / 2) : $vals[$mid];
        }
        return [
            'n' => $n,
            'avg' => round($avg, 2),
            'median' => round($median, 2),
            'min' => round((float) $min, 2),
            'min_month' => $minMonth,
            'max' => round($n > 0 ? max($vals) : 0.0, 2),
            'avg_ghosts' => round($avg - $fantasmas, 2),
            'min_ghosts' => round((float) $min - $fantasmas, 2),
        ];
    };
    $statsAll = $capStats($completeKeys);
    $stats2026 = $capStats($keys2026 ?: $completeKeys);
    $statsLast6 = $capStats($last6Keys ?: $completeKeys);
}
?><!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Break-even — Financeiro</title>
<?= bootstrap_assets() ?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<link rel="stylesheet" href="<?= e(base_path('assets/ui.css')) ?>">
<style>
  :root{
    --be-ink:#0f172a;
    --be-muted:#64748b;
    --be-line:rgba(15,23,42,.08);
    --be-blue:#2563eb;
    --be-cyan:#06b6d4;
    --be-green:#16a34a;
    --be-red:#e11d48;
    --be-amber:#d97706;
  }
  .be-wrap{padding-bottom:20px}
  .be-hero{
    position:relative; overflow:hidden; padding:26px 28px;
    border-radius:28px; color:#f8fafc;
    background:
      radial-gradient(circle at 88% 8%, rgba(56,189,248,.38), transparent 34%),
      radial-gradient(circle at 4% 100%, rgba(37,99,235,.42), transparent 38%),
      linear-gradient(135deg, #0b1220 0%, #111c33 52%, #0f3b52 100%);
    border:1px solid rgba(148,163,184,.18);
    box-shadow:0 26px 60px rgba(15,23,42,.18);
  }
  .be-hero:after{
    content:""; position:absolute; right:-80px; bottom:-120px;
    width:320px; height:320px; border-radius:999px;
    background:radial-gradient(circle, rgba(103,232,249,.22), transparent 68%);
    pointer-events:none;
  }
  .be-hero .eyebrow{font-size:.76rem;letter-spacing:.14em;text-transform:uppercase;color:#7dd3fc;font-weight:800}
  .be-hero h1{font-size:clamp(1.4rem,3vw,2.05rem);margin:7px 0 8px;font-weight:900;color:#fff;line-height:1.12}
  .be-hero .sub{color:#cbd5e1;margin:0;max-width:760px;font-size:.97rem}
  .be-pick{
    display:flex;flex-wrap:wrap;gap:10px;align-items:end;margin-top:18px;padding:12px 14px;
    border-radius:18px;background:rgba(255,255,255,.09);border:1px solid rgba(255,255,255,.18);
    backdrop-filter:blur(10px);
  }
  .be-pick label{display:grid;gap:4px;margin:0;font-size:.7rem;font-weight:800;color:#cbd5e1;text-transform:uppercase;letter-spacing:.08em}
  .be-pick select,.be-pick input[type=number]{min-width:150px;padding:10px 12px;border-radius:12px;font-weight:800;border:1px solid rgba(255,255,255,.25);background:#fff;color:#0f172a}
  .be-pick select{min-width:230px}
  .be-apply{display:inline-flex;align-items:center;gap:7px;padding:10px 14px;border-radius:12px;border:1px solid rgba(255,255,255,.22);background:rgba(255,255,255,.16);color:#fff;font-weight:800;cursor:pointer;transition:background .18s}
  .be-apply:hover{background:rgba(255,255,255,.26)}
  .be-arrow{display:inline-flex;align-items:center;justify-content:center;width:42px;height:42px;border-radius:12px;background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.18);color:#fff;font-weight:900;transition:background .18s,transform .18s}
  .be-arrow:hover{background:rgba(255,255,255,.22);color:#fff;transform:translateY(-1px)}
  .be-arrow.disabled{opacity:.3;pointer-events:none}
  .be-pick .be-small{color:#cbd5e1}
  .be-card{
    margin-top:16px;padding:22px;border-radius:24px;background:rgba(255,255,255,.9);
    border:1px solid var(--be-line);box-shadow:0 16px 40px rgba(15,23,42,.06);
  }
  .be-card-head{display:flex;align-items:center;gap:10px;margin-bottom:12px}
  .be-card-head .ico{width:38px;height:38px;border-radius:12px;display:grid;place-items:center;font-size:1.15rem;background:rgba(37,99,235,.1);color:var(--be-blue)}
  .be-card-head h2{font-size:1.18rem;margin:0;font-weight:900}
  .be-card-head .sub{color:var(--be-muted);font-size:.83rem;margin:2px 0 0}
  .be-kpis{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
  .be-kpi{
    position:relative;padding:18px;border-radius:22px;background:#fff;border:1px solid var(--be-line);
    box-shadow:0 12px 28px rgba(15,23,42,.05);
  }
  .be-kpi .kico{width:38px;height:38px;border-radius:12px;display:grid;place-items:center;font-size:1.15rem;margin-bottom:10px}
  .be-kpi .label{font-size:.73rem;font-weight:800;text-transform:uppercase;letter-spacing:.06em;color:var(--be-muted)}
  .be-kpi .value{font-size:1.55rem;font-weight:900;line-height:1.12;margin-top:5px}
  .be-kpi .hint{font-size:.82rem;color:var(--be-muted);margin-top:5px}
  .be-kpi.target .kico{background:rgba(37,99,235,.12);color:var(--be-blue)}
  .be-kpi.money .kico{background:rgba(6,182,212,.14);color:#0891b2}
  .be-kpi.good .kico{background:rgba(22,163,74,.12);color:var(--be-green)}
  .be-kpi.bad .kico{background:rgba(225,29,72,.12);color:var(--be-red)}
  .be-kpi.good{border-color:rgba(22,163,74,.25);background:linear-gradient(180deg,#fff,#f4fdf7)}
  .be-kpi.bad{border-color:rgba(225,29,72,.25);background:linear-gradient(180deg,#fff,#fff5f8)}
  .be-progress{margin-top:16px;padding:14px 16px;border-radius:18px;background:#fff;border:1px solid var(--be-line)}
  .be-progress-head{display:flex;justify-content:space-between;gap:12px;align-items:center;font-size:.86rem;font-weight:800}
  .be-progress-head .muted{color:var(--be-muted);font-weight:600}
  .be-progress-track{height:12px;border-radius:999px;background:#e2e8f0;overflow:hidden;margin-top:9px}
  .be-progress-fill{height:100%;border-radius:999px;background:linear-gradient(90deg,var(--be-blue),var(--be-cyan));min-width:4px}
  .be-answer{
    margin-top:14px;padding:14px 16px;border-radius:18px;font-size:.93rem;
    background:linear-gradient(135deg,rgba(37,99,235,.07),rgba(6,182,212,.07));
    border:1px solid rgba(37,99,235,.15);color:var(--be-ink);
  }
  .be-answer strong{font-weight:900}
  .be-tag{display:inline-flex;align-items:center;gap:5px;padding:4px 9px;border-radius:999px;font-size:.72rem;font-weight:800;background:rgba(217,119,6,.12);color:#b45309}
  .be-tag.blue{background:rgba(37,99,235,.1);color:var(--be-blue)}
  .be-tag.green{background:rgba(22,163,74,.12);color:#15803d}
  .be-tree{display:grid;gap:14px}
  .be-tree details{
    background:#fff;border:1px solid var(--be-line);border-radius:22px;
    box-shadow:0 12px 30px rgba(15,23,42,.05);overflow:hidden;
  }
  .be-tree summary{list-style:none;cursor:pointer}
  .be-tree summary::-webkit-details-marker{display:none}
  .be-tree .be-sum{
    display:flex;align-items:center;gap:12px;padding:14px 16px;min-height:62px;
  }
  .be-sum:hover{background:rgba(37,99,235,.025)}
  .be-sum-ico{width:40px;height:40px;border-radius:13px;display:grid;place-items:center;font-size:1.2rem;flex:none}
  .be-sum-ico.in{background:rgba(22,163,74,.12);color:var(--be-green)}
  .be-sum-ico.out{background:rgba(225,29,72,.1);color:var(--be-red)}
  .be-sum-text{display:flex;flex-direction:column;line-height:1.15;min-width:0}
  .be-sum-text strong{font-size:.98rem;font-weight:900}
  .be-sum-text small{color:var(--be-muted);font-size:.77rem;font-weight:500;margin-top:3px}
  .be-sum-amt{margin-left:auto;font-weight:900;font-size:1.05rem;white-space:nowrap;letter-spacing:-.01em}
  .be-chev{margin-left:6px;color:var(--be-muted);transition:transform .2s;font-size:.95rem;flex:none}
  .be-tree details[open] > .be-sum .be-chev{transform:rotate(180deg)}
  .be-tree-body{padding:0 16px 16px;display:grid;gap:9px}
  .be-tree-body > .be-note{color:var(--be-muted);font-size:.83rem;margin:0 0 2px}
  .be-tree details details{
    background:#f8fafc;border:1px solid rgba(15,23,42,.07);border-radius:16px;box-shadow:none;
  }
  .be-sub{
    display:flex;align-items:center;gap:10px;padding:11px 13px;min-height:48px;
  }
  .be-sub:hover{background:rgba(37,99,235,.035)}
  .be-sub-ico{width:30px;height:30px;border-radius:10px;display:grid;place-items:center;font-size:.95rem;flex:none;background:rgba(37,99,235,.08);color:var(--be-blue)}
  .be-sub-text{display:flex;flex-direction:column;line-height:1.15;min-width:0}
  .be-sub-text strong{font-size:.88rem;font-weight:800}
  .be-sub-text small{color:var(--be-muted);font-size:.73rem;font-weight:500;margin-top:2px}
  .be-sub-amt{margin-left:auto;font-weight:800;font-size:.9rem;white-space:nowrap}
  .be-sub-body{padding:0 12px 12px}
  .be-tree details details details{background:#fff;margin:0 0 8px}
  .be-tree details details details:last-child{margin-bottom:0}
  .be-mini-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;margin:2px 0 4px}
  .be-mini{padding:10px 12px;border-radius:14px;background:rgba(37,99,235,.055);border:1px solid rgba(37,99,235,.1)}
  .be-mini span{display:block;font-size:.68rem;text-transform:uppercase;letter-spacing:.05em;color:var(--be-muted);font-weight:800}
  .be-mini strong{display:block;margin-top:3px;font-size:.98rem;font-weight:900}
  .be-mini em{display:block;font-style:normal;color:var(--be-muted);font-size:.72rem;margin-top:2px}
  .be-list-wrap{max-height:350px;overflow:auto;border-radius:13px;border:1px solid rgba(15,23,42,.07);background:#fff}
  .be-list-table{width:100%;border-collapse:collapse;font-size:.85rem}
  .be-list-table th{position:sticky;top:0;background:#f8fafc;z-index:1;font-size:.67rem;text-transform:uppercase;letter-spacing:.06em;color:var(--be-muted);padding:8px 10px;text-align:left;border-bottom:1px solid var(--be-line)}
  .be-list-table td{padding:8px 10px;border-bottom:1px solid rgba(148,163,184,.12);vertical-align:top}
  .be-list-table tr:nth-child(even) td{background:rgba(248,250,252,.65)}
  .be-list-table tr:last-child td{border-bottom:none}
  .be-list-table td.num,.be-list-table th.num{text-align:right;white-space:nowrap}
  .be-list-table td:first-child{color:var(--be-muted);white-space:nowrap;font-variant-numeric:tabular-nums}
  .be-table-notes{color:var(--be-muted);font-size:.79rem;margin:7px 0 0}
  .be-prolabore{
    margin-top:16px;padding:22px;border-radius:24px;border:1px solid rgba(37,99,235,.16);
    background:linear-gradient(135deg,rgba(255,255,255,.94),rgba(239,246,255,.92));
    box-shadow:0 16px 40px rgba(15,23,42,.06);
  }
  .be-prolabore .be-kpis{grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
  .be-prolabore .be-kpi{box-shadow:none;background:rgba(255,255,255,.86)}
  .be-prolabore .be-kpi .value{font-size:1.35rem}
  .be-reco{
    margin-top:14px;padding:14px 16px;border-radius:18px;font-size:.9rem;
    background:rgba(22,163,74,.075);border:1px solid rgba(22,163,74,.2);color:var(--be-ink);
  }
  .be-reco strong{font-weight:900}
  .be-reco .warn{display:block;margin-top:6px;color:#92400e;font-size:.84rem}
  .be-details{padding:16px 20px;border-radius:22px;background:rgba(255,255,255,.82);border:1px solid var(--be-line);margin-top:16px}
  .be-details summary{cursor:pointer;font-weight:900;list-style:none}
  .be-details summary::-webkit-details-marker{display:none}
  .be-details summary .bi-chevron-down{transition:transform .2s;margin-left:6px;color:var(--be-muted)}
  .be-details[open] summary .bi-chevron-down{transform:rotate(180deg)}
  .be-details ul{margin:10px 0 0;padding-left:18px;color:var(--be-muted);font-size:.86rem}
  .be-details li{margin:6px 0}
  .be-footer{margin-top:16px;padding:10px 4px;color:var(--be-muted);font-size:.82rem;display:flex;flex-wrap:wrap;gap:8px;justify-content:space-between}
  .be-small{font-size:.82rem;color:var(--be-muted)}
  .be-link{font-weight:800;color:var(--be-blue)}
  @media (max-width:960px){
    .be-kpis,.be-prolabore .be-kpis,.be-mini-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}
  }
  @media (max-width:640px){
    .be-hero{padding:20px}
    .be-card,.be-prolabore{padding:16px;border-radius:20px}
    .be-kpis,.be-prolabore .be-kpis,.be-mini-kpis{grid-template-columns:1fr}
    .be-pick select{min-width:100%;width:100%}
    .be-sum-amt{font-size:.95rem}
    .be-sub-amt{font-size:.82rem}
  }
</style>
</head>
<body>
<div class="wrap be-wrap">
<?php financial_nav($instanceId, 'breakeven'); ?>

<?php if ($planError !== null || $data === null): ?>
  <div class="be-hero">
    <div class="eyebrow">Ponto de equilíbrio</div>
    <h1>Break-even do estúdio</h1>
    <div class="be-answer" style="color:#fff;background:rgba(255,255,255,.1);border-color:rgba(255,255,255,.2);">Não consegui ler a base do Plan Financeiro agora. Erro: <?= e($planError ?? 'sem dados') ?>.</div>
  </div>
<?php else: ?>

  <div class="be-hero enter">
    <div class="eyebrow">Ponto de equilíbrio do estúdio</div>
    <h1>Quanto eu precisava ganhar neste mês?</h1>
    <p class="sub">Escolha o mês. Abra as linhas abaixo para ver quem pagou, para quem você pagou, quando e quanto.</p>
    <form method="get" class="be-pick">
      <input type="hidden" name="instance_id" value="<?= (int) $instanceId ?>">
      <a class="be-arrow <?= $prevMonth ? '' : 'disabled' ?>" href="<?= e(base_path('break-even.php?instance_id=' . (int) $instanceId . ($prevMonth ? '&month=' . urlencode($prevMonth) : '') . '&prolabore=' . urlencode((string) $prolabore))) ?>" title="Mês anterior"><i class="bi bi-chevron-left"></i></a>
      <label for="month">Mês
        <select id="month" name="month" onchange="this.form.submit()">
          <?php foreach ($data['month_order'] as $ym): ?>
            <option value="<?= e($ym) ?>" <?= $ym === $selectedMonth ? 'selected' : '' ?>><?= e($monthLabel($ym)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <a class="be-arrow <?= $nextMonth ? '' : 'disabled' ?>" href="<?= e(base_path('break-even.php?instance_id=' . (int) $instanceId . ($nextMonth ? '&month=' . urlencode($nextMonth) : '') . '&prolabore=' . urlencode((string) $prolabore))) ?>" title="Próximo mês"><i class="bi bi-chevron-right"></i></a>
      <label for="prolabore">Teu pró-labore (R$/mês)
        <input id="prolabore" name="prolabore" type="number" step="100" min="0" max="100000" value="<?= e(number_format($prolabore, 0, '.', '')) ?>">
      </label>
      <button class="be-apply" type="submit"><i class="bi bi-check2"></i> Aplicar</button>
      <span class="be-small">Dados do Plan até <?= e(date('d/m/Y', strtotime($data['data_until']))) ?><?= $isPartial ? ' • mês parcial' : '' ?></span>
    </form>
  </div>

  <div class="be-card enter">
    <div class="be-card-head">
      <div class="ico"><i class="bi bi-graph-up-arrow"></i></div>
      <div>
        <h2><?= e($monthLabel($selectedMonth)) ?></h2>
        <p class="sub"><?= $isPartial ? 'Mês parcial — dados até ' . e(date('d/m/Y', strtotime($data['data_until']))) : 'Mês fechado' ?></p>
      </div>
      <div style="margin-left:auto;"><?= $isPartial ? '<span class="be-tag"><i class="bi bi-clock-history"></i> parcial</span>' : '<span class="be-tag green"><i class="bi bi-check2-circle"></i> fechado</span>' ?></div>
    </div>

    <div class="be-kpis">
      <div class="be-kpi target">
        <div class="kico"><i class="bi bi-bullseye"></i></div>
        <div class="label">Para empatar, precisava ganhar</div>
        <div class="value"><?= e(pbe_money($beRevenue ?? 0, 0)) ?></div>
        <div class="hint">≈ <?= e(pbe_num($beSessions ?? 0, 1)) ?> tatuagens de <?= e(pbe_money($ticket, 0)) ?> no mês</div>
      </div>
      <div class="be-kpi money">
        <div class="kico"><i class="bi bi-cash-stack"></i></div>
        <div class="label">Você já ganhou</div>
        <div class="value"><?= e(pbe_money($revenue, 0)) ?></div>
        <div class="hint">Pix de clientes + cartão (Cielo)</div>
      </div>
      <?php if (($gap ?? 0) >= 0): ?>
        <div class="be-kpi good">
          <div class="kico"><i class="bi bi-check2-circle"></i></div>
          <div class="label">Falta para o break-even</div>
          <div class="value">R$ 0</div>
          <div class="hint">Você já passou o break-even em <?= e(pbe_money($gap ?? 0, 0)) ?> neste mês</div>
        </div>
      <?php else: ?>
        <div class="be-kpi bad">
          <div class="kico"><i class="bi bi-exclamation-triangle"></i></div>
          <div class="label">Falta para o break-even</div>
          <div class="value"><?= e(pbe_money(abs($gap ?? 0), 0)) ?></div>
          <div class="hint">Quanto ainda precisa entrar neste mês</div>
        </div>
      <?php endif; ?>
    </div>

    <div class="be-progress">
      <div class="be-progress-head">
        <span><i class="bi bi-speedometer2"></i> <?= e(pbe_num($pctBreakEven, 1)) ?>% do break-even alcançado</span>
        <span class="muted">Meta do mês: <?= e(pbe_money($beRevenue ?? 0, 0)) ?></span>
      </div>
      <div class="be-progress-track"><div class="be-progress-fill" style="width:<?= e(number_format(min(100, max(0, $pctBreakEven)), 1, '.', '')) ?>%"></div></div>
    </div>

    <div class="be-answer">
      <strong><?= e($monthLabel($selectedMonth)) ?>:</strong>
      entrou <strong><?= e(pbe_money($revenue, 2)) ?></strong>;
      pagou <strong><?= e(pbe_money($variable, 2)) ?></strong> de tatuador + material;
      custos fixos + teu salário <strong><?= e(pbe_money($totalNeededToCover, 2)) ?></strong>;
      <?php if ($resultAfterAll >= 0): ?>
        <strong>sobrou <?= e(pbe_money($resultAfterAll, 2)) ?></strong> depois de tudo.
      <?php else: ?>
        <strong>faltou <?= e(pbe_money(abs($resultAfterAll), 2)) ?></strong> depois de tudo.
      <?php endif; ?>
      <?php if (($gap ?? 0) >= 0): ?>
        Você passou o break-even em <strong><?= e(pbe_money($gap ?? 0, 2)) ?></strong>.
      <?php else: ?>
        Faltaram <strong><?= e(pbe_money(abs($gap ?? 0), 2)) ?></strong> para bater o break-even.
      <?php endif; ?>
    </div>
    <?php if ($isPartial): ?>
      <p class="be-table-notes">Atenção: é mês parcial (dados até <?= e(date('d/m/Y', strtotime($data['data_until']))) ?>). O break-even considera os custos fixos do mês inteiro; ainda pode entrar dinheiro até o fim do mês.</p>
    <?php endif; ?>
  </div>

  <div class="be-card enter">
    <div class="be-card-head">
      <div class="ico" style="background:rgba(22,163,74,.1);color:var(--be-green)"><i class="bi bi-diagram-3"></i></div>
      <div>
        <h2>Entradas e saídas do mês</h2>
        <p class="sub">Clique para abrir. Cada nível mostra o total; abrindo mais, você vê quem pagou ou para quem você pagou, e quando.</p>
      </div>
    </div>

    <div class="be-tree">
      <details>
        <summary>
          <div class="be-sum">
            <div class="be-sum-ico in"><i class="bi bi-arrow-down-left-circle"></i></div>
            <div class="be-sum-text"><strong>Entradas — quanto e como entrou</strong><small>Pix de clientes + cartão Cielo (líquido)</small></div>
            <div class="be-sum-amt"><?= e(pbe_money($totalEntries, 2)) ?></div>
            <i class="bi bi-chevron-down be-chev"></i>
          </div>
        </summary>
        <div class="be-tree-body">
          <div class="be-mini-kpis">
            <div class="be-mini"><span>Sinais de R$ 50</span><strong><?= e(pbe_money($sumSignals, 2)) ?></strong><em><?= e(number_format(count($signals), 0, ',', '.')) ?> pagamentos</em></div>
            <div class="be-mini"><span>Pagamentos (Pix)</span><strong><?= e(pbe_money($sumPayments, 2)) ?></strong><em><?= e(number_format(count($payments), 0, ',', '.')) ?> recebimentos</em></div>
            <div class="be-mini"><span>Cartão (Cielo)</span><strong><?= e(pbe_money($sumCard, 2)) ?></strong><em><?= e(number_format(count($card), 0, ',', '.')) ?> recebimentos</em></div>
            <div class="be-mini"><span>Total entradas</span><strong><?= e(pbe_money($totalEntries, 2)) ?></strong><em><?= e(number_format(count($signals) + count($payments) + count($card), 0, ',', '.')) ?> lançamentos</em></div>
          </div>

          <details>
            <summary>
              <div class="be-sub">
                <div class="be-sub-ico"><i class="bi bi-piggy-bank"></i></div>
                <div class="be-sub-text"><strong>Sinais de R$ 50</strong><small>quem pagou e quando</small></div>
                <div class="be-sub-amt"><?= e(pbe_money($sumSignals, 2)) ?></div>
                <i class="bi bi-chevron-down be-chev"></i>
              </div>
            </summary>
            <div class="be-sub-body">
              <?php if (!$signals): ?>
                <p class="be-table-notes">Nenhum sinal de R$ 50 neste mês.</p>
              <?php else: ?>
                <div class="be-list-wrap">
                  <table class="be-list-table">
                    <thead><tr><th>Data</th><th>Quem pagou</th><th class="num">Valor</th></tr></thead>
                    <tbody>
                    <?php foreach ($signals as $r): ?>
                      <tr>
                        <td><?= e(date('d/m', strtotime($r['date']))) ?></td>
                        <td><?= e($r['party_name'] ?: 'Cliente') ?></td>
                        <td class="num"><?= e(pbe_money($r['amount'], 2)) ?></td>
                      </tr>
                    <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            </div>
          </details>

          <details>
            <summary>
              <div class="be-sub">
                <div class="be-sub-ico"><i class="bi bi-receipt-cutoff"></i></div>
                <div class="be-sub-text"><strong>Pagamentos de tatuagem (Pix)</strong><small>quem pagou e quando</small></div>
                <div class="be-sub-amt"><?= e(pbe_money($sumPayments, 2)) ?></div>
                <i class="bi bi-chevron-down be-chev"></i>
              </div>
            </summary>
            <div class="be-sub-body">
              <?php if (!$payments): ?>
                <p class="be-table-notes">Nenhum pagamento Pix de cliente neste mês.</p>
              <?php else: ?>
                <p class="be-table-notes">Inclui fechamentos de sessão, pomadas, pagamentos parciais e outros valores que não são o sinal de R$ 50.</p>
                <div class="be-list-wrap">
                  <table class="be-list-table">
                    <thead><tr><th>Data</th><th>Quem pagou</th><th class="num">Valor</th></tr></thead>
                    <tbody>
                    <?php foreach ($payments as $r): ?>
                      <tr>
                        <td><?= e(date('d/m', strtotime($r['date']))) ?></td>
                        <td><?= e($r['party_name'] ?: 'Cliente') ?></td>
                        <td class="num"><?= e(pbe_money($r['amount'], 2)) ?></td>
                      </tr>
                    <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            </div>
          </details>

          <details>
            <summary>
              <div class="be-sub">
                <div class="be-sub-ico"><i class="bi bi-credit-card"></i></div>
                <div class="be-sub-text"><strong>Cartão (Cielo)</strong><small>quando entrou</small></div>
                <div class="be-sub-amt"><?= e(pbe_money($sumCard, 2)) ?></div>
                <i class="bi bi-chevron-down be-chev"></i>
              </div>
            </summary>
            <div class="be-sub-body">
              <?php if (!$card): ?>
                <p class="be-table-notes">Nenhum recebimento de cartão neste mês.</p>
              <?php else: ?>
                <p class="be-table-notes">O Cielo já cai líquido no Santander; o extrato não mostra o cliente um por um.</p>
                <div class="be-list-wrap">
                  <table class="be-list-table">
                    <thead><tr><th>Data</th><th>Recebimento</th><th class="num">Valor</th></tr></thead>
                    <tbody>
                    <?php foreach ($card as $r): ?>
                      <tr>
                        <td><?= e(date('d/m', strtotime($r['date']))) ?></td>
                        <td>Cielo (cartão)</td>
                        <td class="num"><?= e(pbe_money($r['amount'], 2)) ?></td>
                      </tr>
                    <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            </div>
          </details>
        </div>
      </details>

      <details>
        <summary>
          <div class="be-sum">
            <div class="be-sum-ico out"><i class="bi bi-arrow-up-right-circle"></i></div>
            <div class="be-sum-text"><strong>Saídas — quanto e para onde foi</strong><small>Tatuadores + material + fixos + teu salário</small></div>
            <div class="be-sum-amt"><?= e(pbe_money($totalCosts, 2)) ?></div>
            <i class="bi bi-chevron-down be-chev"></i>
          </div>
        </summary>
        <div class="be-tree-body">
          <div class="be-mini-kpis">
            <div class="be-mini"><span>Tatuadores</span><strong><?= e(pbe_money($sumArtists, 2)) ?></strong></div>
            <div class="be-mini"><span>Material</span><strong><?= e(pbe_money($sumMaterial, 2)) ?></strong></div>
            <div class="be-mini"><span>Custos fixos</span><strong><?= e(pbe_money($fixedMonthTotal, 2)) ?></strong></div>
            <div class="be-mini"><span>Teu salário</span><strong><?= e(pbe_money($prolabore, 2)) ?></strong></div>
          </div>

          <details>
            <summary>
              <div class="be-sub">
                <div class="be-sub-ico"><i class="bi bi-people"></i></div>
                <div class="be-sub-text"><strong>Tatuadores</strong><small>para quem foi</small></div>
                <div class="be-sub-amt"><?= e(pbe_money($sumArtists, 2)) ?></div>
                <i class="bi bi-chevron-down be-chev"></i>
              </div>
            </summary>
            <div class="be-sub-body">
              <?php if (!$artistsByName): ?>
                <p class="be-table-notes">Nenhum pagamento a tatuador neste mês.</p>
              <?php else: ?>
                <?php foreach ($artistsByName as $name => $list): ?>
                  <details>
                    <summary>
                      <div class="be-sub">
                        <div class="be-sub-ico"><i class="bi bi-person"></i></div>
                        <div class="be-sub-text"><strong><?= e($name) ?></strong></div>
                        <div class="be-sub-amt"><?= e(pbe_money($sum($list), 2)) ?></div>
                        <i class="bi bi-chevron-down be-chev"></i>
                      </div>
                    </summary>
                    <div class="be-sub-body">
                      <div class="be-list-wrap">
                        <table class="be-list-table">
                          <thead><tr><th>Data</th><th>Pagamento</th><th class="num">Valor</th></tr></thead>
                          <tbody>
                          <?php foreach ($sortRows($list) as $r): ?>
                            <tr>
                              <td><?= e(date('d/m', strtotime($r['date']))) ?></td>
                              <td><?= e($r['party_name'] ?: $name) ?></td>
                              <td class="num"><?= e(pbe_money($r['amount'], 2)) ?></td>
                            </tr>
                          <?php endforeach; ?>
                          </tbody>
                        </table>
                      </div>
                    </div>
                  </details>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </details>

          <details>
            <summary>
              <div class="be-sub">
                <div class="be-sub-ico"><i class="bi bi-box-seam"></i></div>
                <div class="be-sub-text"><strong>Material</strong><small>onde foi comprado</small></div>
                <div class="be-sub-amt"><?= e(pbe_money($sumMaterial, 2)) ?></div>
                <i class="bi bi-chevron-down be-chev"></i>
              </div>
            </summary>
            <div class="be-sub-body">
              <?php if (!$materialByName): ?>
                <p class="be-table-notes">Nenhuma compra de material neste mês.</p>
              <?php else: ?>
                <?php foreach ($materialByName as $name => $list): ?>
                  <details>
                    <summary>
                      <div class="be-sub">
                        <div class="be-sub-ico"><i class="bi bi-basket"></i></div>
                        <div class="be-sub-text"><strong><?= e($name) ?></strong></div>
                        <div class="be-sub-amt"><?= e(pbe_money($sum($list), 2)) ?></div>
                        <i class="bi bi-chevron-down be-chev"></i>
                      </div>
                    </summary>
                    <div class="be-sub-body">
                      <div class="be-list-wrap">
                        <table class="be-list-table">
                          <thead><tr><th>Data</th><th>Pagamento</th><th class="num">Valor</th></tr></thead>
                          <tbody>
                          <?php foreach ($sortRows($list) as $r): ?>
                            <tr>
                              <td><?= e(date('d/m', strtotime($r['date']))) ?></td>
                              <td><?= e($r['party_name'] ?: $name) ?></td>
                              <td class="num"><?= e(pbe_money($r['amount'], 2)) ?></td>
                            </tr>
                          <?php endforeach; ?>
                          </tbody>
                        </table>
                      </div>
                    </div>
                  </details>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </details>

          <details>
            <summary>
              <div class="be-sub">
                <div class="be-sub-ico"><i class="bi bi-building"></i></div>
                <div class="be-sub-text"><strong>Custos fixos</strong><small>aluguel, contas e anúncio</small></div>
                <div class="be-sub-amt"><?= e(pbe_money($fixedMonthTotal, 2)) ?></div>
                <i class="bi bi-chevron-down be-chev"></i>
              </div>
            </summary>
            <div class="be-sub-body">
              <p class="be-table-notes">Valores de referência do estúdio (o anúncio entra pelo gasto real do mês).</p>
              <div class="be-mini-kpis">
                <?php foreach ($fixedReference as $item): ?>
                  <div class="be-mini"><span><?= e($item['name']) ?></span><strong><?= e(pbe_money($item['value'], 2)) ?></strong></div>
                <?php endforeach; ?>
                <div class="be-mini"><span>Anúncio (Meta + Google)</span><strong><?= e(pbe_money($adsMonth, 2)) ?></strong></div>
                <?php if ($teamMonth > 0): ?>
                  <div class="be-mini"><span>Outros (Deise)</span><strong><?= e(pbe_money($teamMonth, 2)) ?></strong></div>
                <?php endif; ?>
              </div>
              <details>
                <summary>
                  <div class="be-sub">
                    <div class="be-sub-ico"><i class="bi bi-megaphone"></i></div>
                    <div class="be-sub-text"><strong>Anúncio (Meta + Google)</strong><small>gastos do mês</small></div>
                    <div class="be-sub-amt"><?= e(pbe_money($adsMonth, 2)) ?></div>
                    <i class="bi bi-chevron-down be-chev"></i>
                  </div>
                </summary>
                <div class="be-sub-body">
                  <div class="be-list-wrap">
                    <table class="be-list-table">
                      <thead><tr><th>Data</th><th>Gasto</th><th class="num">Valor</th></tr></thead>
                      <tbody>
                      <?php foreach ($adsRows as $r): ?>
                        <tr>
                          <td><?= e(date('d/m', strtotime($r['date']))) ?></td>
                          <td><?= e($r['party_name'] ?: $r['description']) ?></td>
                          <td class="num"><?= e(pbe_money($r['amount'], 2)) ?></td>
                        </tr>
                      <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                </div>
              </details>
              <?php if ($teamRows): ?>
                <details>
                  <summary>
                    <div class="be-sub">
                      <div class="be-sub-ico"><i class="bi bi-person-badge"></i></div>
                      <div class="be-sub-text"><strong>Outros / Deise</strong><small>pagamentos do mês</small></div>
                      <div class="be-sub-amt"><?= e(pbe_money($teamMonth, 2)) ?></div>
                      <i class="bi bi-chevron-down be-chev"></i>
                    </div>
                  </summary>
                  <div class="be-sub-body">
                    <div class="be-list-wrap">
                      <table class="be-list-table">
                        <thead><tr><th>Data</th><th>Pagamento</th><th class="num">Valor</th></tr></thead>
                        <tbody>
                        <?php foreach ($teamRows as $r): ?>
                          <tr>
                            <td><?= e(date('d/m', strtotime($r['date']))) ?></td>
                            <td><?= e($r['party_name'] ?: $r['description']) ?></td>
                            <td class="num"><?= e(pbe_money($r['amount'], 2)) ?></td>
                          </tr>
                        <?php endforeach; ?>
                        </tbody>
                      </table>
                    </div>
                  </div>
                </details>
              <?php endif; ?>
            </div>
          </details>

          <details>
            <summary>
              <div class="be-sub">
                <div class="be-sub-ico"><i class="bi bi-person-badge"></i></div>
                <div class="be-sub-text"><strong>Teu salário (pró-labore)</strong><small>retirada mensal</small></div>
                <div class="be-sub-amt"><?= e(pbe_money($prolabore, 2)) ?></div>
                <i class="bi bi-chevron-down be-chev"></i>
              </div>
            </summary>
            <div class="be-sub-body">
              <p class="be-table-notes">Aqui é a retirada do Daniel. Valor simulado agora: <strong><?= e(pbe_money($prolabore, 0)) ?>/mês</strong> — muda no campo lá em cima.</p>
            </div>
          </details>
        </div>
      </details>
    </div>
  </div>

  <div class="be-prolabore enter">
    <div class="be-card-head">
      <div class="ico" style="background:rgba(6,182,212,.12);color:#0891b2"><i class="bi bi-wallet2"></i></div>
      <div>
        <h2>Quanto de pró-labore a empresa aguentou pagar?</h2>
        <p class="sub">Baseado nos <?= e(number_format($statsAll['n'], 0, ',', '.')) ?> meses fechados do extrato (<?= e($monthLabel($completeKeys[0] ?? '')) ?> a <?= e($monthLabel(end($completeKeys) ?: '')) ?>). É o que sobra depois de tatuador, material, custos fixos e anúncio — ou seja, o que poderia virar teu salário sem a empresa ficar no vermelho.</p>
      </div>
    </div>
    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:2px 0 14px;">
      <span class="be-small"><i class="bi bi-sliders"></i> Simular pró-labore neste mesmo mês:</span>
      <?php foreach ([8000, 10000, 12000, 14000] as $sim): ?>
        <a class="be-tag <?= abs($prolabore - $sim) < 0.01 ? 'green' : 'blue' ?>" href="<?= e(base_path('break-even.php?instance_id=' . (int) $instanceId . '&month=' . urlencode($selectedMonth) . '&prolabore=' . $sim)) ?>"><?= e(pbe_money($sim, 0)) ?></a>
      <?php endforeach; ?>
    </div>
    <div class="be-kpis">
      <div class="be-kpi target">
        <div class="kico"><i class="bi bi-calendar2-range"></i></div>
        <div class="label">Média de todos os meses fechados</div>
        <div class="value"><?= e(pbe_money($statsAll['avg'], 0)) ?>/mês</div>
        <div class="hint"><?= e(number_format($statsAll['n'], 0, ',', '.')) ?> meses • mediana <?= e(pbe_money($statsAll['median'], 0)) ?> • com fantasmas: <?= e(pbe_money($statsAll['avg_ghosts'], 0)) ?></div>
      </div>
      <div class="be-kpi money">
        <div class="kico"><i class="bi bi-calendar-check"></i></div>
        <div class="label">Média de 2026 (jan–nov)</div>
        <div class="value"><?= e(pbe_money($stats2026['avg'], 0)) ?>/mês</div>
        <div class="hint">Com fantasmas: <?= e(pbe_money($stats2026['avg_ghosts'], 0)) ?>/mês</div>
      </div>
      <div class="be-kpi bad">
        <div class="kico"><i class="bi bi-arrow-down-circle"></i></div>
        <div class="label">Pior mês de 2026</div>
        <div class="value"><?= e(pbe_money($stats2026['min'], 0)) ?></div>
        <div class="hint"><?= e($monthLabel($stats2026['min_month'] ?? '')) ?> • com fantasmas: <?= e(pbe_money($stats2026['min_ghosts'], 0)) ?></div>
      </div>
      <div class="be-kpi">
        <div class="kico" style="background:rgba(100,116,139,.12);color:#475569"><i class="bi bi-arrow-down-circle"></i></div>
        <div class="label">Pior mês de todos</div>
        <div class="value"><?= e(pbe_money($statsAll['min'], 0)) ?></div>
        <div class="hint"><?= e($monthLabel($statsAll['min_month'] ?? '')) ?> • com fantasmas: <?= e(pbe_money($statsAll['min_ghosts'], 0)) ?></div>
      </div>
    </div>
    <div class="be-reco">
      <strong>Na prática:</strong> pela média de 2026, a empresa aguentaria te pagar cerca de <strong><?= e(pbe_money($stats2026['avg'], 0)) ?>/mês</strong> sem prejuízo. O mês mais fraco de 2026 (<?= e($monthLabel($stats2026['min_month'] ?? '')) ?>) só aguentava <strong><?= e(pbe_money($stats2026['min'], 0)) ?></strong> sem contar os R$ 2 mil de fantasmas; com eles, o teto do pior mês cai para <strong><?= e(pbe_money($stats2026['min_ghosts'], 0)) ?></strong>.
      <span class="warn"><i class="bi bi-lightbulb"></i> <strong>Sugestão:</strong> R$ 10.000/mês é possível e confortável pela média de 2026; R$ 8.000 é mais conservador e passa no pior mês se os fantasmas não forem custo extra. Para nunca furar nem no pior mês de 2026 com fantasmas, o teto fica em ~<?= e(pbe_money(floor(($stats2026['min_ghosts']) / 100) * 100, 0)) ?>.</span>
    </div>
    <details class="be-details" style="margin-top:12px;">
      <summary>Ver mês a mês quanto sobrava para o pró-labore <i class="bi bi-chevron-down"></i></summary>
      <div class="table-wrap">
        <table class="be-list-table" style="margin-top:10px;">
          <thead><tr><th>Mês</th><th class="num">Entrou</th><th class="num">Tatuador + material</th><th class="num">Fixos + anúncio + equipe</th><th class="num">Sobrou para pró-labore</th></tr></thead>
          <tbody>
          <?php foreach ($completeCapacity as $ym => $c): ?>
            <tr>
              <td><?= e($monthLabel($ym)) ?></td>
              <td class="num"><?= e(pbe_money($c['revenue'], 2)) ?></td>
              <td class="num"><?= e(pbe_money($c['variable'], 2)) ?></td>
              <td class="num"><?= e(pbe_money($c['fixed'], 2)) ?></td>
              <td class="num" style="font-weight:800;color:<?= $c['capacity'] >= 0 ? '#15803d' : '#be123c' ?>;"><?= $c['capacity'] >= 0 ? '' : '-' ?><?= e(pbe_money(abs($c['capacity']), 2)) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($partialCapacity): ?>
        <p class="be-table-notes">Fora da média por serem parciais: <?php foreach ($partialCapacity as $ym => $c): ?><?= e($monthLabel($ym)) ?> (<?= e(pbe_money($c['capacity'], 2)) ?>)<?= array_key_last($partialCapacity) === $ym ? '' : ' • ' ?><?php endforeach; ?>.</p>
      <?php endif; ?>
    </details>
  </div>

  <details class="be-details">
    <summary>Como essa conta é feita (bem curto) <i class="bi bi-chevron-down"></i></summary>
    <ul>
      <li><strong>Break-even:</strong> é quanto precisa entrar no mês para pagar tatuadores, material, custos fixos e ainda tirar <?= e(pbe_money($prolabore, 0)) ?>. Fórmula: (custos fixos + teu salário) ÷ (1 − % do que entra e vai para tatuador + material).</li>
      <li><strong>Neste mês:</strong> tatuador + material = <?= e(pbe_money($variable, 2)) ?> (<?= e(pbe_num($varRatio * 100, 1)) ?>% do que entrou); custos fixos + teu salário = <?= e(pbe_money($totalNeededToCover, 2)) ?>; break-even = <?= e(pbe_money($beRevenue ?? 0, 2)) ?>.</li>
      <li><strong>Custos fixos:</strong> aluguel, água, luz do estúdio e internet saem das regras recorrentes do Plan; contador R$ 200; anúncio (Meta + Google) pelo valor real do mês. Vivo, condomínio e luz do apartamento ficaram fora.</li>
      <li><strong>Sinal de R$ 50:</strong> faz parte do valor total da tatuagem e já está somado na receita e no ticket. Material: tudo confirmado como material. Cartões de crédito: dívidas pessoais, fora do estúdio.</li>
      <li><strong>“Fantasmas” (~R$ 2 mil/mês):</strong> ainda ficaram fora porque não sabemos se já estão dentro dessas saídas do extrato. Se forem custo extra, é só avisar que eu coloco na conta e o break-even sobe.</li>
      <li><strong>Atualização:</strong> a página lê o banco do Plan Financeiro ao vivo. Quando o Pluggy sincronizar o extrato, os números e os meses novos aparecem aqui sozinhos.</li>
      <li><strong>Limite:</strong> é caixa do extrato, não DRE contábil. Ainda tem <?= e(number_format($data['ticket']['unmatched_deposits'], 0, ',', '.')) ?> sinais sem pagamento casado e <?= e(number_format($data['ticket']['unmatched_payment_count'], 0, ',', '.')) ?> Pix sem sinal no total; podem ser sessões futuras, cartão/dinheiro, pomada ou parcial.</li>
    </ul>
  </details>

  <div class="be-footer">
    <span>Página gerada em <?= e(date('d/m/Y H:i')) ?> • Fonte: plan_financeiro.bank_transactions • <?= e($auth->currentUser()['name'] ?? '') ?>.</span>
    <a class="be-link" href="<?= e(base_path('dashboard.php')) ?>">Voltar ao Financeiro</a>
  </div>

<?php endif; ?>
</div>
</body>
</html>
