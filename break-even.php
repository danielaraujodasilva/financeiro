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
    $recent = $data['periods']['recent'];
    $year = $data['periods']['year'];
    $fx = $data['fixed'];
    $t = $data['ticket'];
    $mat = $data['material'];
    $art = $data['artists'];
    $tot = $data['totals'];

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

    // Mês selecionado: padrão é o mês atual; se não houver dado, o último mês com movimento.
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
    $ticket = (float) $recent['per_session']['ticket'];
    $fixedStudio = (float) $fx['total'];
    $prolabore = (float) $fx['prolabore'];
    $fantasmas = (float) $fx['fantasmas'];
    $teamMonth = (float) $month['team'];
    $monthFixedTotal = round($fixedStudio + $prolabore + $teamMonth, 2);
    $monthVarRatio = $month['revenue'] > 0 ? $month['variable'] / $month['revenue'] : 0.0;
    $monthCmRatio = 1 - $monthVarRatio;
    $monthBeRevenue = $monthCmRatio > 0 ? $monthFixedTotal / $monthCmRatio : null;
    $monthBeSessions = ($monthBeRevenue !== null && $ticket > 0) ? $monthBeRevenue / $ticket : null;
    $monthResult = $month['revenue'] - $month['variable'] - $monthFixedTotal;
    $monthResultGhosts = $monthResult - $fantasmas;
    $monthAboveBelow = $monthBeRevenue !== null ? $month['revenue'] - $monthBeRevenue : null;

    // Tabela do ano (2026)
    $yearRows = [];
    foreach ($data['month_order'] as $ym) {
        $mm = $data['monthly'][$ym];
        $fixedRow = $fixedStudio + $prolabore + (float) $mm['team'];
        $ratio = $mm['revenue'] > 0 ? $mm['variable'] / $mm['revenue'] : 0.0;
        $cm = 1 - $ratio;
        $be = $cm > 0 ? $fixedRow / $cm : null;
        $result = $mm['revenue'] - $mm['variable'] - $fixedRow;
        $yearRows[$ym] = [
            'm' => $mm,
            'fixed' => $fixedRow,
            'be' => $be,
            'result' => $result,
            'above' => $be !== null ? $mm['revenue'] - $be : null,
        ];
    }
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
  .be-hero{padding:22px}
  .be-hero .eyebrow{font-size:.78rem;letter-spacing:.12em;text-transform:uppercase;color:var(--muted);font-weight:800}
  .be-hero h1{font-size:clamp(1.4rem,3vw,2rem);margin:6px 0 8px}
  .be-hero p{color:var(--muted);margin:0;max-width:900px}
  .be-pick{display:flex;flex-wrap:wrap;gap:12px;align-items:end;margin-top:18px;padding:14px 16px;border-radius:18px;background:rgba(255,255,255,.75);border:1px solid var(--line)}
  .be-pick label{display:grid;gap:4px;margin:0;font-size:.78rem;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.05em}
  .be-pick select{min-width:230px;padding:10px 12px;border-radius:12px;font-weight:700}
  .be-section{margin-top:16px}
  .be-section h2{font-size:1.2rem;margin:0 0 6px}
  .be-section h3{font-size:1rem;margin:0 0 8px}
  .be-lead{color:var(--muted);margin:0 0 14px}
  .be-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
  .be-kpi{padding:14px;border-radius:18px;background:rgba(255,255,255,.78);border:1px solid var(--line)}
  .be-kpi .label{font-size:.76rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
  .be-kpi .value{font-size:1.38rem;font-weight:900;line-height:1.15;margin-top:5px}
  .be-kpi .hint{font-size:.82rem;color:var(--muted);margin-top:3px}
  .be-kpi.good{border-color:rgba(22,163,74,.3);background:rgba(22,163,74,.07)}
  .be-kpi.bad{border-color:rgba(225,29,72,.3);background:rgba(225,29,72,.07)}
  .be-callout{padding:14px 16px;border-radius:18px;background:rgba(37,99,235,.07);border:1px solid rgba(37,99,235,.16);margin-top:14px}
  .be-callout.good{background:rgba(22,163,74,.08);border-color:rgba(22,163,74,.2)}
  .be-callout.warn{background:rgba(217,119,6,.08);border-color:rgba(217,119,6,.22)}
  .be-callout p:last-child{margin-bottom:0}
  .be-grid-2{display:grid;grid-template-columns:1fr 1fr;gap:16px}
  .be-grid-3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
  .be-box{padding:16px;border-radius:18px;background:rgba(255,255,255,.72);border:1px solid var(--line)}
  .be-box p{margin:6px 0 0;color:var(--muted);font-size:.9rem}
  .be-box strong.big{display:block;font-size:1.3rem;color:var(--text);margin:4px 0}
  table.be-table{margin:0}
  table.be-table th{font-size:.73rem;white-space:nowrap}
  table.be-table td{font-size:.88rem}
  table.be-table td.num,table.be-table th.num{text-align:right;white-space:nowrap}
  .table-wrap{overflow-x:auto}
  .be-tag{display:inline-block;padding:3px 8px;border-radius:999px;font-size:.73rem;font-weight:800;background:rgba(37,99,235,.1);color:var(--accent)}
  .be-tag.warn{background:rgba(217,119,6,.12);color:#b45309}
  .be-tag.good{background:rgba(22,163,74,.12);color:#15803d}
  .be-tag.bad{background:rgba(225,29,72,.12);color:#be123c}
  .be-selected{background:rgba(37,99,235,.06);font-weight:700}
  .be-month-link{font-weight:800}
  .be-details{padding:16px 20px;border-radius:24px;background:rgba(255,255,255,.72);border:1px solid var(--line);margin-top:16px}
  .be-details summary{cursor:pointer;font-weight:900}
  .be-details ul{margin:10px 0 0;padding-left:18px;color:var(--muted);font-size:.88rem}
  .be-details li{margin:6px 0}
  .be-small{font-size:.84rem;color:var(--muted)}
  .be-footer{margin-top:16px;padding:12px 16px;color:var(--muted);font-size:.85rem}
  @media (max-width:900px){
    .be-kpis,.be-grid-2,.be-grid-3{grid-template-columns:1fr}
    .be-pick select{min-width:100%;width:100%}
  }
</style>
</head>
<body>
<div class="wrap">
<?php financial_nav($instanceId, 'breakeven'); ?>

<?php if ($planError !== null || $data === null): ?>
  <div class="card be-hero">
    <h1 class="headline">Break-even do estúdio</h1>
    <div class="be-callout warn">
      <strong>Não consegui ler a base do Plan Financeiro agora.</strong>
      <p class="mb-0 be-small">Erro: <?= e($planError ?? 'sem dados') ?>.</p>
    </div>
  </div>
<?php else: ?>

  <div class="card be-hero enter">
    <div class="eyebrow">Break-even • Estúdio Cereja</div>
    <h1>Quanto precisa entrar para pagar tudo e ainda tirar R$ 8 mil?</h1>
    <p>Escolha o mês aqui embaixo. A conta usa o extrato do Plan Financeiro e já desconta tatuadores, material, custos fixos e o teu pró-labore.</p>
    <form method="get" class="be-pick">
      <input type="hidden" name="instance_id" value="<?= (int) $instanceId ?>">
      <label for="month">Mês que você quer olhar
        <select id="month" name="month" onchange="this.form.submit()">
          <?php foreach ($data['month_order'] as $ym): ?>
            <option value="<?= e($ym) ?>" <?= $ym === $selectedMonth ? 'selected' : '' ?>><?= e($monthLabel($ym)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <noscript><button class="btn btn-primary" type="submit">Ver mês</button></noscript>
      <span class="be-small">Dados do extrato até <?= e(date('d/m/Y', strtotime($data['data_until']))) ?>.</span>
    </form>
  </div>

  <div class="be-section card enter">
    <h2><?= e($monthLabel($selectedMonth)) ?></h2>
    <p class="be-lead">Resumo que importa: entrou <strong><?= e(pbe_money($month['revenue'], 2)) ?></strong>; pagou <strong><?= e(pbe_money($month['variable'], 2)) ?></strong> de tatuador e material; depois dos custos fixos e do teu salário, <strong><?= $monthResult >= 0 ? 'sobrou' : 'faltou' ?> <?= e(pbe_money(abs($monthResult), 2)) ?></strong>.</p>
    <div class="be-kpis">
      <div class="be-kpi">
        <div class="label">Entrou no caixa</div>
        <div class="value"><?= e(pbe_money($month['revenue'], 0)) ?></div>
        <div class="hint">Pix de clientes <?= e(pbe_money($month['client_pix'], 0)) ?> + cartão <?= e(pbe_money($month['cielo'], 0)) ?></div>
      </div>
      <div class="be-kpi">
        <div class="label">Tatuador + material</div>
        <div class="value"><?= e(pbe_money($month['variable'], 0)) ?></div>
        <div class="hint">Tatuadores <?= e(pbe_money($month['artists'], 0)) ?> • material <?= e(pbe_money($month['material'], 0)) ?></div>
      </div>
      <div class="be-kpi">
        <div class="label">Fixos + teu salário</div>
        <div class="value"><?= e(pbe_money($monthFixedTotal, 0)) ?></div>
        <div class="hint">Fixos <?= e(pbe_money($fixedStudio, 0)) ?> + pró-labore <?= e(pbe_money($prolabore, 0)) ?><?= $teamMonth > 0 ? ' + Deise ' . e(pbe_money($teamMonth, 0)) : '' ?></div>
      </div>
      <div class="be-kpi <?= $monthResult >= 0 ? 'good' : 'bad' ?>">
        <div class="label">Sobrou depois de tudo</div>
        <div class="value"><?= $monthResult >= 0 ? '' : '-' ?><?= e(pbe_money(abs($monthResult), 0)) ?></div>
        <div class="hint">Já descontando teu salário de <?= e(pbe_money($prolabore, 0)) ?></div>
      </div>
    </div>

    <div class="be-callout <?= ($monthAboveBelow ?? 0) >= 0 ? 'good' : 'warn' ?>">
      <p class="mb-2"><strong>Break-even deste mês: <?= e(pbe_money($monthBeRevenue ?? 0, 0)) ?>.</strong>
        Em <?= e($monthLabel($selectedMonth)) ?>, com o custo de tatuador/material daquele mês, você precisava faturar isso para pagar tudo e tirar R$ 8 mil.
        Você faturou <?= e(pbe_money($month['revenue'], 0)) ?> — ficou <strong><?= e(pbe_money(abs($monthAboveBelow ?? 0), 0)) ?> <?= ($monthAboveBelow ?? 0) >= 0 ? 'acima' : 'abaixo' ?></strong> do break-even.</p>
      <p class="mb-0 be-small">Em tatuagens: o break-even daria cerca de <strong><?= e(pbe_num($monthBeSessions ?? 0, 1)) ?> tatuagens/mês</strong> (usando o ticket médio de <?= e(pbe_money($ticket, 0)) ?>). Neste mês entraram <?= e(number_format($month['dep50_n'], 0, ',', '.')) ?> sinais de R$ 50. Se entrar os R$ 2 mil de “fantasmas”, o resultado depois de tudo fica <?= $monthResultGhosts >= 0 ? 'positivo em ' . e(pbe_money($monthResultGhosts, 0)) : 'negativo em ' . e(pbe_money(abs($monthResultGhosts), 0)) ?>.</p>
    </div>

    <details class="be-details" style="margin-top:14px;">
      <summary>Ver de onde saíram os números deste mês</summary>
      <ul>
        <li>Entrou no caixa: <?= e(pbe_money($month['revenue'], 2)) ?> (Pix de clientes <?= e(pbe_money($month['client_pix'], 2)) ?> + cartão Cielo líquido <?= e(pbe_money($month['cielo'], 2)) ?>).</li>
        <li>Tatuadores: <?= e(pbe_money($month['artists'], 2)) ?> • material: <?= e(pbe_money($month['material'], 2)) ?> • total <?= e(pbe_money($month['variable'], 2)) ?>.</li>
        <li>Custos fixos: <?= e(pbe_money($fixedStudio, 2)) ?>/mês • pró-labore: <?= e(pbe_money($prolabore, 2)) ?> • outros (Deise): <?= e(pbe_money($teamMonth, 2)) ?>.</li>
        <li>Custo de tatuador + material em % da receita: <?= e(pbe_num($monthVarRatio * 100, 1)) ?>%. É esse percentual que eu uso para achar o break-even do mês: fixos + salário dividido pelo que sobra de cada R$ 1,00.</li>
        <?php if ($selectedMonth === substr((string) $data['data_until'], 0, 7)): ?>
          <li><strong>Mês parcial:</strong> os dados vão até <?= e(date('d/m/Y', strtotime($data['data_until']))) ?>; os custos fixos considerados são do mês inteiro.</li>
        <?php endif; ?>
      </ul>
    </details>
  </div>

  <div class="be-section card enter">
    <h2>Como está o ano de 2026</h2>
    <p class="be-lead">Clique no mês para abrir o resumo lá em cima. “Sobrou” já desconta tatuador, material, custos fixos e teu salário de R$ 8 mil. “Break-even” é o faturamento que empataria tudo no mês.</p>
    <div class="table-wrap">
      <table class="be-table">
        <thead>
          <tr>
            <th>Mês</th>
            <th class="num">Entrou</th>
            <th class="num">Tatuador + material</th>
            <th class="num">Fixos + teu salário</th>
            <th class="num">Sobrou depois de tudo</th>
            <th class="num">Break-even</th>
            <th>Situação</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($yearRows as $ym => $row): ?>
          <?php $mm = $row['m']; ?>
          <tr class="<?= $ym === $selectedMonth ? 'be-selected' : '' ?>">
            <td><a class="be-month-link" href="<?= e(base_path('break-even.php?instance_id=' . (int) $instanceId . '&month=' . urlencode($ym))) ?>"><?= e($monthLabel($ym)) ?></a></td>
            <td class="num"><?= e(pbe_money($mm['revenue'], 0)) ?></td>
            <td class="num"><?= e(pbe_money($mm['variable'], 0)) ?></td>
            <td class="num"><?= e(pbe_money($row['fixed'], 0)) ?></td>
            <td class="num" style="color:<?= $row['result'] >= 0 ? '#15803d' : '#be123c' ?>;font-weight:800;"><?= $row['result'] >= 0 ? '' : '-' ?><?= e(pbe_money(abs($row['result']), 0)) ?></td>
            <td class="num"><?= e(pbe_money($row['be'] ?? 0, 0)) ?></td>
            <td><span class="be-tag <?= ($row['above'] ?? 0) >= 0 ? 'good' : 'bad' ?>"><?= ($row['above'] ?? 0) >= 0 ? 'acima' : 'abaixo' ?> <?= e(pbe_money(abs($row['above'] ?? 0), 0)) ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="be-small mt-2 mb-0">Em jan–abr/2026 aparecem Pix para a Deise (R$ <?= e(number_format($art['team_total'], 2, ',', '.')) ?> no total) como “outros”; em jun–nov ela não aparece. O mês selecionado no topo usa os números reais dele, não a média.</p>
  </div>

  <div class="be-section card enter">
    <h2>As três contas que importam (sem contabilês)</h2>
    <p class="be-lead">Aqui está a média de jun–nov/2026, que é o momento atual do estúdio. O mês selecionado acima pode variar.</p>
    <div class="be-grid-3">
      <div class="be-box">
        <h3>1. Quanto custa uma tatuagem</h3>
        <strong class="big"><?= e(pbe_money($recent['per_session']['variable'], 0)) ?></strong>
        <p>Ticket médio: <?= e(pbe_money($recent['per_session']['ticket'], 0)) ?>. Desse valor saem <strong><?= e(pbe_money($recent['per_session']['artist'], 0)) ?></strong> de tatuador e <strong><?= e(pbe_money($recent['per_session']['material'], 0)) ?></strong> de material. Sobram <strong><?= e(pbe_money($recent['per_session']['contribution'], 0)) ?></strong> para pagar aluguel, anúncio, água, luz, contador e teu salário.</p>
      </div>
      <div class="be-box">
        <h3>2. Custos fixos do estúdio</h3>
        <strong class="big"><?= e(pbe_money($fixedStudio, 0)) ?>/mês</strong>
        <p>Aluguel <?= e(pbe_money(1100, 0)) ?> • anúncio (Meta+Google) <?= e(pbe_money($fx['ads_recent_avg'], 0)) ?> • água <?= e(pbe_money(163.96, 0)) ?> • internet <?= e(pbe_money(99.99, 0)) ?> • luz do estúdio <?= e(pbe_money(33.18, 0)) ?> • contador <?= e(pbe_money(200, 0)) ?>. Fora: teu salário e itens pessoais (Vivo, condomínio, luz do apto).</p>
      </div>
      <div class="be-box">
        <h3>3. Break-even do estúdio</h3>
        <strong class="big"><?= e(pbe_money($fixedStudio + $prolabore, 0)) ?>/mês</strong>
        <p>Fixos <?= e(pbe_money($fixedStudio, 0)) ?> + teu salário <?= e(pbe_money($prolabore, 0)) ?>. Como sobram <?= e(pbe_money($recent['per_session']['contribution'], 0)) ?> por tatuagem, precisa de <strong><?= e(pbe_num($recent['scenarios'][1]['be_sessions'], 1)) ?> tatuagens/mês</strong> (~<?= e(pbe_num($recent['scenarios'][1]['be_sessions'] / 4.33, 1)) ?>/semana). Com mais R$ 2 mil de fantasmas: <strong><?= e(pbe_num($recent['scenarios'][2]['be_sessions'], 1)) ?> tatuagens/mês</strong>.</p>
      </div>
    </div>
  </div>

  <div class="be-section card enter">
    <h2>Ticket médio: quanto o cliente paga por tatuagem</h2>
    <p class="be-lead">O sinal de R$ 50 é abatido na hora do pagamento, mas faz parte do valor total. Quando o cliente paga R$ 750 depois de já ter pagado R$ 50, a tatuagem foi de R$ 800.</p>
    <div class="be-kpis">
      <div class="be-kpi">
        <div class="label">Ticket médio por tatuagem</div>
        <div class="value"><?= e(pbe_money($t['matched_avg'], 0)) ?></div>
        <div class="hint">Pareando sinal + pagamento (<?= e(number_format($t['matched_count'], 0, ',', '.')) ?> tatuagens em 2026)</div>
      </div>
      <div class="be-kpi">
        <div class="label">Sinais de R$ 50 em 2026</div>
        <div class="value"><?= e(number_format($t['deposit_count'], 0, ',', '.')) ?></div>
        <div class="hint"><?= e(pbe_money($t['deposit_total'], 0)) ?> — quase metade das transações</div>
      </div>
      <div class="be-kpi">
        <div class="label">R$ 750 + R$ 1.150</div>
        <div class="value"><?= e(pbe_num($t['combined_share_value'], 1)) ?>%</div>
        <div class="hint">Só 42 recebimentos; do valor total, é só isso</div>
      </div>
      <div class="be-kpi">
        <div class="label">Outra conferência</div>
        <div class="value"><?= e(pbe_money($t['revenue_per_deposit'], 0)) ?></div>
        <div class="hint">Receita total de 2026 ÷ 408 sinais = ticket médio</div>
      </div>
    </div>
    <div class="be-grid-2 mt-3">
      <div class="table-wrap">
        <table class="be-table">
          <thead><tr><th>Valor que o cliente pagou</th><th class="num">Qtd.</th><th class="num">Total</th></tr></thead>
          <tbody>
            <tr><td>R$ 50 (sinal)</td><td class="num"><?= e(number_format($t['key_50']['n'], 0, ',', '.')) ?></td><td class="num"><?= e(pbe_money($t['key_50']['total'], 2)) ?></td></tr>
            <tr><td>R$ 750</td><td class="num"><?= e(number_format($t['key_750']['n'], 0, ',', '.')) ?></td><td class="num"><?= e(pbe_money($t['key_750']['total'], 2)) ?></td></tr>
            <tr><td>R$ 1.150</td><td class="num"><?= e(number_format($t['key_1150']['n'], 0, ',', '.')) ?></td><td class="num"><?= e(pbe_money($t['key_1150']['total'], 2)) ?></td></tr>
            <?php foreach (array_slice($t['top_amounts'], 0, 5) as $g): ?>
              <?php if (in_array((float) $g['amount'], [50.0, 750.0, 1150.0], true)) continue; ?>
              <tr><td>R$ <?= e(number_format($g['amount'], 2, ',', '.')) ?></td><td class="num"><?= e(number_format($g['n'], 0, ',', '.')) ?></td><td class="num"><?= e(pbe_money($g['total'], 2)) ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="be-box">
        <h3>O que isso quer dizer</h3>
        <p>Não é verdade que quase tudo é R$ 750 ou R$ 1.150. Esses dois valores juntos são <strong><?= e(pbe_num($t['combined_share_value'], 1)) ?>%</strong> do dinheiro que entrou. Tem muita tatuagem de R$ 650, R$ 950, R$ 850, R$ 1.050, R$ 700 e até de R$ 100/200 (pomada, complemento, pagamento parcial etc.).</p>
        <p>O ticket médio que eu uso é <strong><?= e(pbe_money($t['matched_avg'], 2)) ?></strong>, bem perto da tabela oficial de R$ 799.</p>
        <p class="be-small">Ainda há <?= e(number_format($t['unmatched_deposits'], 0, ',', '.')) ?> sinais de R$ 50 sem pagamento casado e <?= e(number_format($t['unmatched_payment_count'], 0, ',', '.')) ?> Pix sem sinal; podem ser sessões futuras, pagamento no cartão/dinheiro, pomada ou pagamento parcial.</p>
      </div>
    </div>
  </div>

  <div class="be-section card enter">
    <h2>Material e tatuadores em 2026</h2>
    <p class="be-lead">Tudo que apareceu como material foi confirmado por você: é material mesmo. Os cartões de crédito são dívidas pessoais e ficaram fora; o que é do estúdio foi pago via Pix/débito no Santander e está no extrato.</p>
    <div class="be-grid-2">
      <div>
        <h3>Material: <?= e(pbe_money($mat['total'], 2)) ?> (<?= e(pbe_num($mat['share_revenue'], 2)) ?>% da receita)</h3>
        <div class="table-wrap">
          <table class="be-table">
            <thead><tr><th>Origem</th><th class="num">Valor</th></tr></thead>
            <tbody>
              <tr><td>Lojas/fornecedores (Sensen, Electric Ink, DragoArt, AcoNasAgulhas, Tribo do Sol)</td><td class="num"><?= e(pbe_money($mat['store_total'], 2)) ?></td></tr>
              <?php foreach ($mat['pf_breakdown'] as $row): ?>
                <tr><td><?= e($row['name']) ?> (Pix)</td><td class="num"><?= e(pbe_money($row['value'], 2)) ?></td></tr>
              <?php endforeach; ?>
              <tr><td><strong>Total material</strong></td><td class="num"><strong><?= e(pbe_money($mat['total'], 2)) ?></strong></td></tr>
            </tbody>
          </table>
        </div>
      </div>
      <div>
        <h3>Tatuadores: <?= e(pbe_money($art['total'], 2)) ?> (<?= e(pbe_num($art['share_revenue'], 2)) ?>% da receita)</h3>
        <div class="table-wrap">
          <table class="be-table">
            <thead><tr><th>Tatuador</th><th class="num">Pix</th><th class="num">Valor</th></tr></thead>
            <tbody>
              <?php foreach ($art['breakdown'] as $row): ?>
                <tr><td><?= e($row['name']) ?></td><td class="num"><?= e(number_format($row['count'], 0, ',', '.')) ?></td><td class="num"><?= e(pbe_money($row['value'], 2)) ?></td></tr>
              <?php endforeach; ?>
              <tr><td><strong>Total tatuadores</strong></td><td></td><td class="num"><strong><?= e(pbe_money($art['total'], 2)) ?></strong></td></tr>
            </tbody>
          </table>
        </div>
        <p class="be-small mt-2 mb-0">Além disso, teve <?= e(pbe_money($art['team_total'], 2)) ?> de Pix para a Deise em jan–abr/2026 (equipe/atendimento), fora do time de tatuadores.</p>
      </div>
    </div>
  </div>

  <details class="be-details">
    <summary>Regras da conta (se quiser conferir)</summary>
    <ul>
      <li><strong>Base:</strong> <?= e(number_format($data['rows_used'], 0, ',', '.')) ?> lançamentos do Santander via Pluggy, de 2025 até <?= e(date('d/m/Y', strtotime($data['data_until']))) ?>. A planilha antiga do Santander foi ignorada para não contar jun–jul/2026 duas vezes. O foco desta página é 2026.</li>
      <li><strong>Entrou no caixa:</strong> Pix de clientes + Cielo (cartão já líquido). Não entram Cielo, Theo, Aline, Francielen e empresas que não são clientes.</li>
      <li><strong>Cartões de crédito:</strong> dívidas pessoais, fora do estúdio; o que é do estúdio foi pago por Pix/débito do Santander e está no extrato.</li>
      <li><strong>Materiais:</strong> lojas + Pix para Uedrison, Camilo, Edson e Edmara — todos confirmados como material.</li>
      <li><strong>Ticket:</strong> sinal de R$ 50 + pagamento seguinte do mesmo CPF/CNPJ em até 90 dias. Ticket médio <?= e(pbe_money($t['matched_avg'], 2)) ?> em <?= e(number_format($t['matched_count'], 0, ',', '.')) ?> tatuagens.</li>
      <li><strong>Custos fixos:</strong> aluguel R$ 1.100, Sabesp R$ 163,96, Enel Estúdio R$ 33,18, internet estúdio R$ 99,99, marketing real (Meta+Google, média jun–nov) R$ <?= e(number_format($fx['ads_recent_avg'], 2, ',', '.')) ?> e contador R$ 200. O R$ 600 de out/nov foi pontual. Fora do cálculo: Vivo R$ 238,14, condomínio R$ 303,71 e luz do apto R$ 216,84 (total R$ 758,69).</li>
      <li><strong>É caixa do extrato, não DRE contábil:</strong> não há provisão de imposto variável, depreciação, 13º/férias nem reserva de manutenção.</li>
      <li><strong>Mês selecionado:</strong> usa o custo de tatuador/material daquele mês. A média de jun–nov é usada só nos três cartões de referência e no ticket.</li>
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
