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
    $prolabore = (float) $fx['prolabore'];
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
}
?><!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Break-even — Financeiro</title>
<?= bootstrap_assets() ?>
<link rel="stylesheet" href="<?= e(base_path('assets/ui.css')) ?>">
<style>
  .be-top{padding:22px}
  .be-top .eyebrow{font-size:.78rem;letter-spacing:.12em;text-transform:uppercase;color:var(--muted);font-weight:800}
  .be-top h1{font-size:clamp(1.35rem,3vw,1.9rem);margin:6px 0 8px}
  .be-top .sub{color:var(--muted);margin:0;max-width:850px}
  .be-pick{display:flex;flex-wrap:wrap;gap:10px;align-items:end;margin-top:16px;padding:14px 16px;border-radius:18px;background:rgba(255,255,255,.75);border:1px solid var(--line)}
  .be-pick label{display:grid;gap:4px;margin:0;font-size:.74rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.05em}
  .be-pick select{min-width:240px;padding:10px 12px;border-radius:12px;font-weight:800}
  .be-arrow{display:inline-flex;align-items:center;justify-content:center;padding:10px 13px;border-radius:12px;background:rgba(37,99,235,.08);border:1px solid var(--line);font-weight:900}
  .be-arrow.disabled{opacity:.35;pointer-events:none}
  .be-section{margin-top:16px}
  .be-section h2{font-size:1.15rem;margin:0 0 8px}
  .be-lead{color:var(--muted);margin:0 0 12px}
  .be-kpis{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
  .be-kpi{padding:16px;border-radius:20px;background:rgba(255,255,255,.8);border:1px solid var(--line)}
  .be-kpi .label{font-size:.76rem;font-weight:800;text-transform:uppercase;letter-spacing:.05em;color:var(--muted)}
  .be-kpi .value{font-size:1.55rem;font-weight:900;line-height:1.15;margin-top:6px}
  .be-kpi .hint{font-size:.84rem;color:var(--muted);margin-top:4px}
  .be-kpi.good{border-color:rgba(22,163,74,.32);background:rgba(22,163,74,.08)}
  .be-kpi.bad{border-color:rgba(225,29,72,.32);background:rgba(225,29,72,.07)}
  .be-summary-line{margin:14px 0 0;padding:12px 14px;border-radius:16px;background:rgba(37,99,235,.07);border:1px solid rgba(37,99,235,.15);font-size:.95rem}
  .be-summary-line strong{font-weight:900}
  .be-tree{margin-top:16px;display:grid;gap:12px}
  .be-tree details{padding:12px 16px;border-radius:18px;background:rgba(255,255,255,.78);border:1px solid var(--line)}
  .be-tree details details{background:rgba(255,255,255,.55);border-radius:14px;padding:10px 12px;margin:8px 0}
  .be-tree details details details{background:rgba(255,255,255,.7);border-radius:12px;padding:8px 10px;margin:7px 0}
  .be-tree summary{cursor:pointer;font-weight:900;font-size:1rem;list-style-position:outside}
  .be-tree details > summary .amt{float:right;color:var(--accent);margin-left:12px}
  .be-tree details[open] > summary{margin-bottom:10px}
  .be-tree .tree-note{color:var(--muted);font-size:.86rem;margin:6px 0 10px}
  .be-tree details details > summary{font-size:.93rem;font-weight:800}
  .be-tree details details > summary .amt{font-weight:900}
  .be-list-wrap{max-height:360px;overflow:auto;border-radius:12px;border:1px solid var(--line);background:rgba(255,255,255,.65)}
  .be-list-table{width:100%;border-collapse:collapse;font-size:.86rem}
  .be-list-table th{position:sticky;top:0;background:#fff;z-index:1;font-size:.7rem;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);padding:8px 10px;text-align:left;border-bottom:1px solid var(--line)}
  .be-list-table td{padding:8px 10px;border-bottom:1px solid rgba(148,163,184,.13);vertical-align:top}
  .be-list-table td.num,.be-list-table th.num{text-align:right;white-space:nowrap}
  .be-list-table tr:last-child td{border-bottom:none}
  .be-mini-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;margin:0 0 10px}
  .be-mini{padding:10px 12px;border-radius:12px;background:rgba(37,99,235,.06);border:1px solid rgba(37,99,235,.12)}
  .be-mini span{display:block;font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);font-weight:800}
  .be-mini strong{display:block;margin-top:3px;font-size:1.02rem}
  .be-tag{display:inline-block;padding:2px 8px;border-radius:999px;font-size:.72rem;font-weight:800;background:rgba(217,119,6,.12);color:#b45309}
  .be-summary-actions{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin-top:8px}
  .be-small{font-size:.84rem;color:var(--muted)}
  .be-details{padding:16px 20px;border-radius:22px;background:rgba(255,255,255,.72);border:1px solid var(--line);margin-top:16px}
  .be-details summary{cursor:pointer;font-weight:900}
  .be-details ul{margin:10px 0 0;padding-left:18px;color:var(--muted);font-size:.88rem}
  .be-details li{margin:6px 0}
  .be-footer{margin-top:16px;padding:12px 16px;color:var(--muted);font-size:.85rem}
  @media (max-width:900px){
    .be-kpis,.be-mini-kpis{grid-template-columns:1fr}
    .be-pick select{min-width:100%;width:100%}
  }
</style>
</head>
<body>
<div class="wrap">
<?php financial_nav($instanceId, 'breakeven'); ?>

<?php if ($planError !== null || $data === null): ?>
  <div class="card be-top">
    <h1 class="headline">Break-even do estúdio</h1>
    <div class="be-summary-line">Não consegui ler a base do Plan Financeiro agora. Erro: <?= e($planError ?? 'sem dados') ?>.</div>
  </div>
<?php else: ?>

  <div class="card be-top enter">
    <div class="eyebrow">Ponto de equilíbrio do estúdio</div>
    <h1>Quanto eu precisava ganhar neste mês?</h1>
    <p class="sub">Escolha o mês e veja em 3 números. Clique nas linhas abaixo para abrir o que entrou e o que saiu, nível por nível.</p>
    <form method="get" class="be-pick">
      <input type="hidden" name="instance_id" value="<?= (int) $instanceId ?>">
      <a class="be-arrow <?= $prevMonth ? '' : 'disabled' ?>" href="<?= e(base_path('break-even.php?instance_id=' . (int) $instanceId . ($prevMonth ? '&month=' . urlencode($prevMonth) : ''))) ?>" title="Mês anterior">◀</a>
      <label for="month">Mês
        <select id="month" name="month" onchange="this.form.submit()">
          <?php foreach ($data['month_order'] as $ym): ?>
            <option value="<?= e($ym) ?>" <?= $ym === $selectedMonth ? 'selected' : '' ?>><?= e($monthLabel($ym)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <a class="be-arrow <?= $nextMonth ? '' : 'disabled' ?>" href="<?= e(base_path('break-even.php?instance_id=' . (int) $instanceId . ($nextMonth ? '&month=' . urlencode($nextMonth) : ''))) ?>" title="Próximo mês">▶</a>
      <noscript><button class="btn btn-primary" type="submit">Ver mês</button></noscript>
      <span class="be-small">Dados do Plan até <?= e(date('d/m/Y', strtotime($data['data_until']))) ?><?= $isPartial ? ' • mês parcial' : '' ?></span>
    </form>
  </div>

  <div class="be-section card enter">
    <div class="be-summary-actions">
      <h2><?= e($monthLabel($selectedMonth)) ?></h2>
      <?php if ($isPartial): ?><span class="be-tag">Mês parcial: dados até <?= e(date('d/m/Y', strtotime($data['data_until']))) ?></span><?php endif; ?>
    </div>
    <div class="be-kpis">
      <div class="be-kpi">
        <div class="label">Para empatar, precisava ganhar</div>
        <div class="value"><?= e(pbe_money($beRevenue ?? 0, 0)) ?></div>
        <div class="hint">≈ <?= e(pbe_num($beSessions ?? 0, 1)) ?> tatuagens de <?= e(pbe_money($ticket, 0)) ?> no mês</div>
      </div>
      <div class="be-kpi">
        <div class="label">Você já ganhou</div>
        <div class="value"><?= e(pbe_money($revenue, 0)) ?></div>
        <div class="hint">Pix de clientes + cartão (Cielo)</div>
      </div>
      <?php if (($gap ?? 0) >= 0): ?>
        <div class="be-kpi good">
          <div class="label">Falta para o break-even</div>
          <div class="value">R$ 0</div>
          <div class="hint">Você já passou o break-even em <?= e(pbe_money($gap ?? 0, 0)) ?> neste mês</div>
        </div>
      <?php else: ?>
        <div class="be-kpi bad">
          <div class="label">Falta para o break-even</div>
          <div class="value"><?= e(pbe_money(abs($gap ?? 0), 0)) ?></div>
          <div class="hint">Quanto ainda precisa entrar neste mês</div>
        </div>
      <?php endif; ?>
    </div>

    <div class="be-summary-line">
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
      <p class="be-small mt-2 mb-0">Atenção: é mês parcial (dados até <?= e(date('d/m/Y', strtotime($data['data_until']))) ?>). O break-even considera os custos fixos do mês inteiro; ainda pode entrar dinheiro até o fim do mês.</p>
    <?php endif; ?>
  </div>

  <div class="be-section card enter">
    <h2>Entradas e saídas do mês</h2>
    <p class="be-lead">Clique para abrir. Cada nível mostra o total; abrindo mais, você vê quem pagou ou para quem você pagou, e quando.</p>

    <div class="be-tree">
      <details>
        <summary>Entradas — quanto e como entrou <span class="amt"><?= e(pbe_money($totalEntries, 2)) ?></span></summary>
        <p class="tree-note">Total que entrou no caixa: Pix de clientes + cartão Cielo (líquido).</p>
        <div class="be-mini-kpis">
          <div class="be-mini"><span>Sinais de R$ 50</span><strong><?= e(pbe_money($sumSignals, 2)) ?></strong><?= e(number_format(count($signals), 0, ',', '.')) ?> pagamentos</div>
          <div class="be-mini"><span>Pagamentos (Pix)</span><strong><?= e(pbe_money($sumPayments, 2)) ?></strong><?= e(number_format(count($payments), 0, ',', '.')) ?> recebimentos</div>
          <div class="be-mini"><span>Cartão (Cielo)</span><strong><?= e(pbe_money($sumCard, 2)) ?></strong><?= e(number_format(count($card), 0, ',', '.')) ?> recebimentos</div>
          <div class="be-mini"><span>Total entradas</span><strong><?= e(pbe_money($totalEntries, 2)) ?></strong><?= e(number_format(count($signals) + count($payments) + count($card), 0, ',', '.')) ?> lançamentos</div>
        </div>

        <details>
          <summary>Sinais de R$ 50 — quem pagou e quando <span class="amt"><?= e(pbe_money($sumSignals, 2)) ?></span></summary>
          <?php if (!$signals): ?>
            <p class="tree-note">Nenhum sinal de R$ 50 neste mês.</p>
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
        </details>

        <details>
          <summary>Pagamentos de tatuagem (Pix) — quem pagou e quando <span class="amt"><?= e(pbe_money($sumPayments, 2)) ?></span></summary>
          <?php if (!$payments): ?>
            <p class="tree-note">Nenhum pagamento Pix de cliente neste mês.</p>
          <?php else: ?>
            <p class="tree-note">Inclui fechamentos de sessão, pomadas, pagamentos parciais e outros valores que não são o sinal de R$ 50.</p>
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
        </details>

        <details>
          <summary>Cartão (Cielo) — quando entrou <span class="amt"><?= e(pbe_money($sumCard, 2)) ?></span></summary>
          <?php if (!$card): ?>
            <p class="tree-note">Nenhum recebimento de cartão neste mês.</p>
          <?php else: ?>
            <p class="tree-note">O Cielo já cai líquido no Santander; o extrato não mostra o cliente um por um.</p>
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
        </details>
      </details>

      <details>
        <summary>Saídas — quanto e para onde foi <span class="amt"><?= e(pbe_money($totalCosts, 2)) ?></span></summary>
        <p class="tree-note">Aqui está o que precisa ser coberto: tatuadores + material + custos fixos + teu salário de <?= e(pbe_money($prolabore, 0)) ?>.</p>
        <div class="be-mini-kpis">
          <div class="be-mini"><span>Tatuadores</span><strong><?= e(pbe_money($sumArtists, 2)) ?></strong></div>
          <div class="be-mini"><span>Material</span><strong><?= e(pbe_money($sumMaterial, 2)) ?></strong></div>
          <div class="be-mini"><span>Custos fixos</span><strong><?= e(pbe_money($fixedMonthTotal, 2)) ?></strong></div>
          <div class="be-mini"><span>Teu salário</span><strong><?= e(pbe_money($prolabore, 2)) ?></strong></div>
        </div>

        <details>
          <summary>Tatuadores — para quem foi <span class="amt"><?= e(pbe_money($sumArtists, 2)) ?></span></summary>
          <?php if (!$artistsByName): ?>
            <p class="tree-note">Nenhum pagamento a tatuador neste mês.</p>
          <?php else: ?>
            <?php foreach ($artistsByName as $name => $list): ?>
              <details>
                <summary><?= e($name) ?> <span class="amt"><?= e(pbe_money($sum($list), 2)) ?></span></summary>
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
              </details>
            <?php endforeach; ?>
          <?php endif; ?>
        </details>

        <details>
          <summary>Material — onde foi comprado <span class="amt"><?= e(pbe_money($sumMaterial, 2)) ?></span></summary>
          <?php if (!$materialByName): ?>
            <p class="tree-note">Nenhuma compra de material neste mês.</p>
          <?php else: ?>
            <?php foreach ($materialByName as $name => $list): ?>
              <details>
                <summary><?= e($name) ?> <span class="amt"><?= e(pbe_money($sum($list), 2)) ?></span></summary>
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
              </details>
            <?php endforeach; ?>
          <?php endif; ?>
        </details>

        <details>
          <summary>Custos fixos — aluguel, contas e anúncio <span class="amt"><?= e(pbe_money($fixedMonthTotal, 2)) ?></span></summary>
          <p class="tree-note">Valores de referência do estúdio (o anúncio entra pelo gasto real do mês).</p>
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
            <summary>Anúncio (Meta + Google) — gastos do mês <span class="amt"><?= e(pbe_money($adsMonth, 2)) ?></span></summary>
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
          </details>
          <?php if ($teamRows): ?>
            <details>
              <summary>Outros / Deise — pagamentos do mês <span class="amt"><?= e(pbe_money($teamMonth, 2)) ?></span></summary>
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
            </details>
          <?php endif; ?>
        </details>

        <details>
          <summary>Teu salário (pró-labore) — valor fixo <span class="amt"><?= e(pbe_money($prolabore, 2)) ?></span></summary>
          <p class="tree-note">Aqui é a retirada do Daniel. Por enquanto estou usando R$ 8.000/mês como referência.</p>
        </details>
      </details>
    </div>
  </div>

  <details class="be-details">
    <summary>Como essa conta é feita (bem curto)</summary>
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

  <div class="card be-footer">
    Página gerada em <?= e(date('d/m/Y H:i')) ?> • Fonte: plan_financeiro.bank_transactions • <?= e($auth->currentUser()['name'] ?? '') ?>.
    <a href="<?= e(base_path('dashboard.php')) ?>">Voltar ao Financeiro</a>
  </div>

<?php endif; ?>
</div>
</body>
</html>
