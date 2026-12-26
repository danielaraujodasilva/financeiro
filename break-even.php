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
    $base = $recent['scenarios'][1];
    $operational = $recent['scenarios'][0];
    $conservative = $recent['scenarios'][2];
    $t = $data['ticket'];
    $mat = $data['material'];
    $art = $data['artists'];
    $fx = $data['fixed'];
    $tot = $data['totals'];
    $maxRevenue = 0.0;
    foreach ($data['monthly'] as $m) {
        $maxRevenue = max($maxRevenue, (float) $m['revenue']);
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
  .be-hero h1{font-size:clamp(1.45rem,3vw,2.1rem);margin:6px 0 6px}
  .be-hero .sub{color:var(--muted);max-width:850px}
  .be-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-top:18px}
  .be-kpi{padding:15px;border-radius:18px;background:rgba(255,255,255,.78);border:1px solid var(--line)}
  .be-kpi .label{color:var(--muted);font-size:.8rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em}
  .be-kpi .value{font-size:1.45rem;font-weight:900;line-height:1.15;margin-top:6px}
  .be-kpi .hint{font-size:.82rem;color:var(--muted);margin-top:4px}
  .be-section{margin-top:16px}
  .be-section h2{font-size:1.15rem;margin:0 0 6px}
  .be-section .lead{color:var(--muted);margin:0 0 14px}
  .be-grid-2{display:grid;grid-template-columns:1.05fr .95fr;gap:16px}
  .be-callout{padding:14px 16px;border-radius:18px;background:rgba(37,99,235,.07);border:1px solid rgba(37,99,235,.16);color:var(--text)}
  .be-callout.warn{background:rgba(217,119,6,.08);border-color:rgba(217,119,6,.22)}
  .be-callout.good{background:rgba(22,163,74,.08);border-color:rgba(22,163,74,.2)}
  .be-callout p:last-child{margin-bottom:0}
  .formula{background:#0f172a;color:#e2e8f0;border-radius:18px;padding:16px 18px;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.9rem;line-height:1.7;overflow-x:auto}
  .formula b{color:#67e8f9}
  .be-calc{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:10px}
  .be-calc label{font-size:.78rem;color:var(--muted);font-weight:700;margin:0;gap:4px}
  .be-calc input{padding:10px 12px;border-radius:12px}
  .be-calc-out{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-top:12px}
  .be-calc-out .box{padding:12px;border-radius:16px;background:rgba(255,255,255,.75);border:1px solid var(--line)}
  .be-calc-out .box span{display:block;font-size:.78rem;color:var(--muted);font-weight:700}
  .be-calc-out .box strong{display:block;font-size:1.25rem;margin-top:3px}
  .table-wrap{overflow-x:auto}
  table.be-table{margin:0}
  table.be-table th{font-size:.75rem;white-space:nowrap}
  table.be-table td{font-size:.9rem}
  table.be-table td.num,table.be-table th.num{text-align:right;white-space:nowrap}
  .be-bar{height:8px;border-radius:999px;background:rgba(37,99,235,.12);overflow:hidden;min-width:80px}
  .be-bar > i{display:block;height:100%;background:linear-gradient(90deg,var(--accent),var(--accent2));border-radius:999px}
  .be-tag{display:inline-block;padding:3px 8px;border-radius:999px;font-size:.74rem;font-weight:800;background:rgba(37,99,235,.1);color:var(--accent)}
  .be-tag.warn{background:rgba(217,119,6,.12);color:#b45309}
  .be-tag.good{background:rgba(22,163,74,.12);color:#15803d}
  .be-two{display:grid;grid-template-columns:1fr 1fr;gap:16px}
  .be-two h3{font-size:.98rem;margin:0 0 8px}
  .be-list{margin:0;padding-left:18px;color:var(--text)}
  .be-list li{margin:7px 0}
  .be-small{font-size:.84rem;color:var(--muted)}
  .be-highlight{background:rgba(37,99,235,.045)}
  .be-footer{margin-top:16px;padding:12px 16px;color:var(--muted);font-size:.85rem}
  @media (max-width:900px){
    .be-kpis,.be-grid-2,.be-two,.be-calc,.be-calc-out{grid-template-columns:1fr}
  }
</style>
</head>
<body>
<div class="wrap">
<?php financial_nav($instanceId, 'breakeven'); ?>

<?php if ($planError !== null || $data === null): ?>
  <div class="card be-hero">
    <h1 class="headline">Ponto de equilíbrio do estúdio</h1>
    <div class="be-callout warn">
      <strong>Não consegui ler a base do Plan Financeiro agora.</strong>
      <p class="mb-0 be-small">Erro: <?= e($planError ?? 'sem dados') ?>. Confira se o MySQL/plan_financeiro está de pé.</p>
    </div>
  </div>
<?php else: ?>

  <div class="card be-hero enter">
    <div class="eyebrow">Break-even • Estúdio Cereja</div>
    <h1>Ponto de equilíbrio do estúdio</h1>
    <p class="sub mb-0">
      Conta feita a partir do extrato do <strong>Plan Financeiro</strong> (importação Pluggy do Santander),
      com dados até <strong><?= e(date('d/m/Y', strtotime($data['data_until']))) ?></strong>.
      Para as médias, usei os meses fechados de <strong>jun–nov/2026</strong>; dezembro até o dia 24 aparece na tabela mês a mês, mas não entra na média.
    </p>
    <div class="be-kpis">
      <div class="be-kpi">
        <div class="label">Break-even com pró-labore R$ 8 mil</div>
        <div class="value"><?= e(pbe_money($base['be_revenue'], 0)) ?>/mês</div>
        <div class="hint"><?= e(pbe_num($base['be_sessions'], 1)) ?> sessões/mês • ~<?= e(pbe_num($base['be_sessions'] / 4.33, 1)) ?> por semana</div>
      </div>
      <div class="be-kpi">
        <div class="label">Receita média (jun–nov)</div>
        <div class="value"><?= e(pbe_money($recent['avg']['revenue'], 0)) ?>/mês</div>
        <div class="hint">Pix de clientes + Cielo (cartão líquido)</div>
      </div>
      <div class="be-kpi">
        <div class="label">Folga sobre o break-even</div>
        <div class="value"><?= e(pbe_money($base['margin_vs_avg'], 0)) ?>/mês</div>
        <div class="hint"><?= e(pbe_num($base['margin_pct'], 1)) ?>% acima do ponto de equilíbrio</div>
      </div>
      <div class="be-kpi">
        <div class="label">Custo variável por sessão</div>
        <div class="value"><?= e(pbe_money($recent['per_session']['variable'], 0)) ?></div>
        <div class="hint"><?= e(pbe_num($recent['var_pct'], 1)) ?>% de um ticket de <?= e(pbe_money($recent['per_session']['ticket'], 0)) ?></div>
      </div>
    </div>
  </div>

  <div class="be-section card enter">
    <h2>Leitura rápida</h2>
    <div class="be-grid-2">
      <div class="be-callout good">
        <p class="mb-2"><strong>A conta que importa:</strong> com o custo fixo do estúdio + R$ 8 mil de pró-labore, o estúdio precisa faturar cerca de <strong><?= e(pbe_money($base['be_revenue'], 0)) ?>/mês</strong> (~<strong><?= e(pbe_num($base['be_sessions'], 0)) ?> sessões</strong>) só para empatar.</p>
        <p class="mb-0">A média de jun–nov foi <strong><?= e(pbe_money($recent['avg']['revenue'], 0)) ?>/mês</strong>. Ou seja, sobra aproximadamente <strong><?= e(pbe_money($base['margin_vs_avg'], 0)) ?>/mês</strong> acima do break-even. Se entrar os R$ 2 mil “fantasmas”, o break-even sobe para <strong><?= e(pbe_money($conservative['be_revenue'], 0)) ?>/mês</strong> (~<?= e(pbe_num($conservative['be_sessions'], 0)) ?> sessões).</p>
      </div>
      <div class="be-callout">
        <p class="mb-2"><strong>O custo de uma tatuagem não é 50% do preço.</strong> Na média dos últimos 6 meses fechados, o custo variável por sessão é <strong><?= e(pbe_money($recent['per_session']['variable'], 2)) ?></strong>:</p>
        <ul class="be-list mb-2">
          <li>Repasse a tatuadores: <strong><?= e(pbe_money($recent['per_session']['artist'], 2)) ?></strong> por sessão</li>
          <li>Material: <strong><?= e(pbe_money($recent['per_session']['material'], 2)) ?></strong> por sessão</li>
          <li>Margem de contribuição: <strong><?= e(pbe_money($recent['per_session']['contribution'], 2)) ?></strong> por sessão</li>
        </ul>
        <p class="mb-0 be-small">Quem faz a sessão muda o custo: sessão feita por você tem custo variável baixo (mais o seu pró-labore no fixo); sessão feita por tatuador parceiro já sai com o repasse dele. Por isso o break-even usa a média real do mix.</p>
      </div>
    </div>
  </div>

  <div class="be-section card enter">
    <h2>A conta, destrinchada</h2>
    <p class="lead">As fórmulas são simples. O difícil é classificar o extrato — e é isso que a página mostra embaixo.</p>
    <div class="be-grid-2">
      <div class="formula">
        <b>Margem de contribuição por sessão</b><br>
        = ticket médio − (repasse a tatuadores + material)<br><br>
        <b>Break-even em faturamento</b><br>
        = custos fixos ÷ (% de margem de contribuição)<br><br>
        <b>Break-even em sessões</b><br>
        = break-even em faturamento ÷ ticket médio<br><br>
        <b>Folga</b><br>
        = receita média − break-even em faturamento
      </div>
      <div>
        <div class="be-calc">
          <label>Ticket médio (R$)
            <input class="calc-input" id="calc_ticket" type="number" step="0.01" value="<?= e(number_format($recent['per_session']['ticket'], 2, '.', '')) ?>">
          </label>
          <label>Custo variável (%)
            <input class="calc-input" id="calc_var" type="number" step="0.01" value="<?= e(number_format($recent['var_pct'], 2, '.', '')) ?>">
          </label>
          <label>Fixos do estúdio (R$/mês)
            <input class="calc-input" id="calc_fixed" type="number" step="0.01" value="<?= e(number_format($fx['total'], 2, '.', '')) ?>">
          </label>
          <label>Pró-labore (R$/mês)
            <input class="calc-input" id="calc_prolabore" type="number" step="0.01" value="<?= e(number_format($fx['prolabore'], 2, '.', '')) ?>">
          </label>
          <label>Extras/fantasmas (R$/mês)
            <input class="calc-input" id="calc_extras" type="number" step="0.01" value="0">
          </label>
        </div>
        <div class="be-calc-out">
          <div class="box"><span>Break-even faturamento</span><strong id="calc_be_rev">—</strong></div>
          <div class="box"><span>Break-even sessões/mês</span><strong id="calc_be_sess">—</strong></div>
          <div class="box"><span>Folga vs receita média</span><strong id="calc_folga">—</strong></div>
        </div>
        <p class="be-small mt-2 mb-0">Receita média usada na folga: <?= e(pbe_money($recent['avg']['revenue'], 2)) ?>/mês (jun–nov/2026). Mexe nos campos pra ver como o break-even se move.</p>
      </div>
    </div>
  </div>

  <div class="be-section card enter">
    <h2>Ticket médio dos clientes pelos Pix recebidos</h2>
    <p class="lead">Aqui está a parte que você achava difícil de estimar. O extrato não confirma que “a maioria é 50, 750 ou 1150” em valor — mas dá pra estimar o ticket por sessão pareando o sinal de R$ 50 com o pagamento seguinte do mesmo cliente.</p>

    <div class="be-kpis" style="grid-template-columns:repeat(4,minmax(0,1fr));">
      <div class="be-kpi"><div class="label">Pix de clientes em 2026</div><div class="value"><?= e(pbe_money($t['client_total'], 0)) ?></div><div class="hint"><?= e(number_format($t['client_count'], 0, ',', '.')) ?> recebimentos (até 24/12)</div></div>
      <div class="be-kpi"><div class="label">Sinais de R$ 50</div><div class="value"><?= e(number_format($t['deposit_count'], 0, ',', '.')) ?></div><div class="hint"><?= e(pbe_money($t['deposit_total'], 0)) ?> • <?= e(pbe_num($t['top_amounts_share_value_50'], 1)) ?>% do valor</div></div>
      <div class="be-kpi"><div class="label">Ticket por sessão (sinal + pagamento)</div><div class="value"><?= e(pbe_money($t['matched_avg'], 0)) ?></div><div class="hint"><?= e(number_format($t['matched_count'], 0, ',', '.')) ?> sessões pareadas • mediana <?= e(pbe_money($t['matched_median'], 0)) ?></div></div>
      <div class="be-kpi"><div class="label">Receita total ÷ sinais</div><div class="value"><?= e(pbe_money($t['revenue_per_deposit'], 0)) ?></div><div class="hint">Cross-check com a receita de 2026: <?= e(pbe_money($tot['revenue'], 0)) ?> ÷ <?= e(number_format($t['deposit_count'], 0, ',', '.')) ?> sinais</div></div>
    </div>

    <div class="be-callout mt-3">
      <p class="mb-2"><strong>Tua hipótese vs. o extrato:</strong> o R$ 50 é mesmo o valor mais frequente em número de transações (<?= e(pbe_num($t['top_amounts_share_count_50'], 1)) ?>% dos recebimentos). Mas em <strong>valor</strong> ele é só <?= e(pbe_num($t['top_amounts_share_value_50'], 1)) ?>%. Os R$ 750 e R$ 1.150 juntos dão <?= e(number_format($t['combined_750_1150']['n'], 0, ',', '.')) ?> recebimentos e <?= e(pbe_money($t['combined_750_1150']['total'], 0)) ?>, ou <strong><?= e(pbe_num($t['combined_share_value'], 1)) ?>%</strong> do valor. O resto é uma cauda larga de valores (650, 950, 850, 1.050, 700, 100, 200...).</p>
      <p class="mb-0 be-small">O ticket médio de sessão ficou em <strong><?= e(pbe_money($t['matched_avg'], 2)) ?></strong>, bem perto da tabela oficial de R$ 799. Os R$ 50 de sinal <strong>já estão somados ao valor da tatuagem</strong>: entram na receita total e, no pareamento, o ticket é o pagamento + R$ 50. Ainda há <?= e(number_format($t['unmatched_deposits'], 0, ',', '.')) ?> sinais de R$ 50 sem pagamento casado no extrato e <?= e(number_format($t['unmatched_payment_count'], 0, ',', '.')) ?> Pix sem sinal casado (<?= e(pbe_money($t['unmatched_payment_total'], 0)) ?>) — podem ser sessões futuras, pagamento no cartão/dinheiro, pomadas ou pagamentos parciais.</p>
    </div>

    <h3 class="mt-3" style="font-size:1rem;">Valores mais frequentes nos Pix de clientes (2026)</h3>
    <div class="table-wrap">
      <table class="be-table">
        <thead><tr><th>Valor</th><th class="num">Qtd.</th><th class="num">Total</th><th class="num">% do valor</th><th class="num">% das transações</th></tr></thead>
        <tbody>
        <?php foreach ($t['top_amounts'] as $g): ?>
          <tr class="<?= (abs($g['amount'] - 50) < 0.005 || abs($g['amount'] - 750) < 0.005 || abs($g['amount'] - 1150) < 0.005) ? 'be-highlight' : '' ?>">
            <td><strong><?= e(pbe_money($g['amount'], 2)) ?></strong></td>
            <td class="num"><?= e(number_format($g['n'], 0, ',', '.')) ?></td>
            <td class="num"><?= e(pbe_money($g['total'], 2)) ?></td>
            <td class="num"><?= e(pbe_num($g['share_value'], 1)) ?>%</td>
            <td class="num"><?= e(pbe_num($g['share_count'], 1)) ?>%</td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="be-section card enter">
    <h2>Compras de material de tatuagem</h2>
    <p class="lead">Dá pra rastrear sim. O Plan separa lojas conhecidas e Pix para pessoa física, mas o Daniel confirmou em 25/12/2026 que <strong>todos os Pix identificados como material são material mesmo</strong>. Então os dois blocos entram no custo variável.</p>
    <div class="be-kpis" style="grid-template-columns:repeat(3,minmax(0,1fr));">
      <div class="be-kpi"><div class="label">Material total em 2026</div><div class="value"><?= e(pbe_money($mat['total'], 0)) ?></div><div class="hint"><?= e(pbe_num($mat['share_revenue'], 2)) ?>% da receita identificada</div></div>
      <div class="be-kpi"><div class="label">Lojas identificadas</div><div class="value"><?= e(pbe_money($mat['store_total'], 0)) ?></div><div class="hint">Sensen, Electric Ink, DragoArt, AcoNasAgulhas e Tribo do Sol</div></div>
      <div class="be-kpi"><div class="label">Pix PF de material</div><div class="value"><?= e(pbe_money($mat['pf_total'], 0)) ?></div><div class="hint">Uedrison, Camilo, Edson, Edmara — material confirmado</div></div>
    </div>

    <div class="be-two mt-3">
      <div>
        <h3>Lojas / fornecedores claros</h3>
        <div class="table-wrap">
          <table class="be-table">
            <thead><tr><th>Loja</th><th class="num">Qtd.</th><th class="num">Total</th></tr></thead>
            <tbody>
            <?php foreach ($mat['store_breakdown'] as $row): ?>
              <tr><td><?= e($row['name']) ?></td><td class="num"><?= e(number_format($row['count'], 0, ',', '.')) ?></td><td class="num"><?= e(pbe_money($row['value'], 2)) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <p class="be-small mt-2 mb-0">“Tribo do Sol Tattoo” entrou como loja/fornecedor (Pix de R$ 330 em 07/12), confirmado como material.</p>
      </div>
      <div>
        <h3>Pix para pessoa física (categoria Materiais no Plan)</h3>
        <div class="table-wrap">
          <table class="be-table">
            <thead><tr><th>Pessoa</th><th class="num">Qtd.</th><th class="num">Total</th></tr></thead>
            <tbody>
            <?php foreach ($mat['pf_breakdown'] as $row): ?>
              <tr><td><?= e($row['name']) ?></td><td class="num"><?= e(number_format($row['count'], 0, ',', '.')) ?></td><td class="num"><?= e(pbe_money($row['value'], 2)) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <p class="be-small mt-2 mb-0">Confirmado pelo Daniel: esses Pix são compra de material mesmo (tinta, agulha, revendedor etc.), não repasse a tatuador. Entram no custo variável.</p>
      </div>
    </div>
    <div class="be-callout good mt-3">
      <p class="mb-0"><strong>Cartões de crédito:</strong> são dívidas pessoais, não do estúdio, e ficam fora do custo. O que é do estúdio foi pago via Pix/débito direto do Santander e já está no extrato. As lojas claras somam <?= e(pbe_money($mat['store_total'], 0)) ?> em 2026; o resto do material são os Pix para pessoa física confirmados como material.</p>
    </div>
  </div>

  <div class="be-section card enter">
    <h2>Pagamentos a tatuadores</h2>
    <p class="lead">Estes são os repasses que aparecem no extrato e que batem com tatuadores/parceiros do CRM. Eles entram como custo variável (saem por sessão/receita).</p>
    <div class="be-kpis" style="grid-template-columns:repeat(3,minmax(0,1fr));">
      <div class="be-kpi"><div class="label">Repasses a tatuadores em 2026</div><div class="value"><?= e(pbe_money($art['total'], 0)) ?></div><div class="hint"><?= e(pbe_num($art['share_revenue'], 2)) ?>% da receita identificada</div></div>
      <div class="be-kpi"><div class="label">Maior repasse: Theo</div><div class="value"><?= e(pbe_money($art['breakdown'][0]['value'] ?? 0, 0)) ?></div><div class="hint"><?= e(number_format($art['breakdown'][0]['count'] ?? 0, 0, ',', '.')) ?> Pix em 2026</div></div>
      <div class="be-kpi"><div class="label">Outros pagamentos (Deise)</div><div class="value"><?= e(pbe_money($art['team_total'], 0)) ?></div><div class="hint">Jan–abr/2026 • provável equipe/atendimento, não tatuadora</div></div>
    </div>
    <div class="table-wrap mt-3">
      <table class="be-table">
        <thead><tr><th>Tatuador / parceiro</th><th class="num">Qtd. Pix</th><th class="num">Total 2026</th><th class="num">% da receita</th></tr></thead>
        <tbody>
        <?php foreach ($art['breakdown'] as $row): ?>
          <tr>
            <td><?= e($row['name']) ?></td>
            <td class="num"><?= e(number_format($row['count'], 0, ',', '.')) ?></td>
            <td class="num"><?= e(pbe_money($row['value'], 2)) ?></td>
            <td class="num"><?= e(pbe_num($tot['revenue'] > 0 ? 100 * $row['value'] / $tot['revenue'] : 0, 2)) ?>%</td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="be-small mt-2 mb-0">Theo concentra a maior parte. Aline Leite aparece em nov–dez/2026 (R$ <?= e(number_format(($art['breakdown'][3]['value'] ?? 0), 2, ',', '.')) ?>). Kayo apareceu em jun–ago e Fernando em ago–dez. Se algum desses Pix for aluguel de cadeira, guest ou reembolso, a classificação precisa mudar.</p>
  </div>

  <div class="be-section card enter">
    <h2>Custos fixos usados no cálculo</h2>
    <p class="lead">Mapeei o que o Plan tem como recorrente/lançado para o estúdio. O marketing entrou pelo valor real pago no extrato (Meta + Google), não pela meta de R$ 700.</p>
    <div class="table-wrap">
      <table class="be-table">
        <thead><tr><th>Item</th><th class="num">R$/mês</th><th>Fonte / observação</th></tr></thead>
        <tbody>
        <?php foreach ($fx['items'] as $item): ?>
          <tr>
            <td><?= e($item['name']) ?> <?= $item['included'] ? '<span class="be-tag good">incluído</span>' : '<span class="be-tag warn">fora</span>' ?></td>
            <td class="num"><?= e(pbe_money($item['value'], 2)) ?></td>
            <td class="be-small"><?= e($item['source']) ?></td>
          </tr>
        <?php endforeach; ?>
          <tr><td><strong>Total fixo do estúdio</strong></td><td class="num"><strong><?= e(pbe_money($fx['total'], 2)) ?></strong></td><td class="be-small">Soma dos itens incluídos</td></tr>
          <tr><td>Pró-labore do Daniel</td><td class="num"><?= e(pbe_money($fx['prolabore'], 2)) ?></td><td class="be-small">Estimativa da memória financeira (custo de vida ~R$ 8 mil)</td></tr>
          <tr><td>“Fantasmas”</td><td class="num"><?= e(pbe_money($fx['fantasmas'], 2)) ?></td><td class="be-small">As saídas sem nome do diagnóstico (~R$ 2 mil/mês)</td></tr>
        </tbody>
      </table>
    </div>
    <h3 class="mt-3" style="font-size:1rem;">Itens que deixei fora (revisar)</h3>
    <div class="table-wrap">
      <table class="be-table">
        <thead><tr><th>Item</th><th class="num">R$/mês</th><th>Por que ficou fora</th></tr></thead>
        <tbody>
        <?php foreach ($fx['optional'] as $item): ?>
          <tr><td><?= e($item['name']) ?></td><td class="num"><?= e(pbe_money($item['value'], 2)) ?></td><td class="be-small"><?= e($item['note']) ?></td></tr>
        <?php endforeach; ?>
          <tr><td><strong>Total dos itens fora</strong></td><td class="num"><strong><?= e(pbe_money($fx['optional_total'], 2)) ?></strong></td><td class="be-small">Se algum for do estúdio, o break-even sobe</td></tr>
        </tbody>
      </table>
    </div>
  </div>

  <div class="be-section card enter">
    <h2>Break-even — cenários</h2>
    <p class="lead">Cenário principal com a média de <strong>jun–nov/2026</strong>: receita média <?= e(pbe_money($recent['avg']['revenue'], 2)) ?>/mês, margem de contribuição de <strong><?= e(pbe_num($recent['cm_pct'], 2)) ?>%</strong>, ticket de <strong><?= e(pbe_money($recent['per_session']['ticket'], 2)) ?></strong>.</p>
    <div class="table-wrap">
      <table class="be-table">
        <thead>
          <tr><th>Cenário</th><th class="num">Fixo total/mês</th><th class="num">Break-even faturamento</th><th class="num">Sessões/mês</th><th class="num">Folga vs receita média</th></tr>
        </thead>
        <tbody>
        <?php foreach ($recent['scenarios'] as $sc): ?>
          <tr class="<?= $sc['name'] === 'Com pró-labore de R$ 8.000' ? 'be-highlight' : '' ?>">
            <td><strong><?= e($sc['name']) ?></strong></td>
            <td class="num"><?= e(pbe_money($sc['fixed_total'], 2)) ?></td>
            <td class="num"><?= e(pbe_money($sc['be_revenue'], 2)) ?></td>
            <td class="num"><?= e(pbe_num($sc['be_sessions'], 1)) ?></td>
            <td class="num"><?= e(pbe_money($sc['margin_vs_avg'], 2)) ?> <span class="be-small">(<?= e(pbe_num($sc['margin_pct'], 1)) ?>%)</span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="be-grid-2 mt-3">
      <div class="be-callout">
        <p class="mb-2"><strong>Se usar a média de jan–nov/2026</strong> (inclui meses mais fracos e menos repasse), a margem sobe para <?= e(pbe_num($year['cm_pct'], 2)) ?>% e o break-even com pró-labore cai para <strong><?= e(pbe_money($year['scenarios'][1]['be_revenue'], 0)) ?>/mês</strong> (~<?= e(pbe_num($year['scenarios'][1]['be_sessions'], 0)) ?> sessões). A diferença mostra que o custo variável subiu no segundo semestre.</p>
        <p class="mb-0 be-small">A conta com jan–nov é mais otimista; a de jun–nov reflete melhor o momento atual (Theo mais caro em volume, Aline entrando, marketing maior).</p>
      </div>
      <div class="be-callout">
        <p class="mb-2"><strong>Sensibilidade do ticket</strong> (break-even base com pró-labore, fixo <?= e(pbe_money($base['fixed_total'], 0)) ?>/mês):</p>
        <div class="table-wrap">
          <table class="be-table">
            <thead><tr><th>Ticket</th><th class="num">Sessões/mês</th></tr></thead>
            <tbody>
              <tr><td><?= e(pbe_money(700, 0)) ?></td><td class="num"><?= e(pbe_num($base['be_sessions'] * $recent['per_session']['ticket'] / 700, 1)) ?></td></tr>
              <tr class="be-highlight"><td><?= e(pbe_money($recent['per_session']['ticket'], 0)) ?> (atual)</td><td class="num"><?= e(pbe_num($base['be_sessions'], 1)) ?></td></tr>
              <tr><td><?= e(pbe_money(900, 0)) ?></td><td class="num"><?= e(pbe_num($base['be_sessions'] * $recent['per_session']['ticket'] / 900, 1)) ?></td></tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  <div class="be-section card enter">
    <h2>Mês a mês — 2026</h2>
    <p class="lead">Receita = Pix de clientes + Cielo (cartão já líquido). Variável = repasse a tatuadores + material. Dezembro está até o dia 24 e não entra na média dos cenários.</p>
    <div class="table-wrap">
      <table class="be-table">
        <thead>
          <tr>
            <th>Mês</th>
            <th class="num">Pix clientes</th>
            <th class="num">Cielo</th>
            <th>Receita</th>
            <th class="num">Artistas</th>
            <th class="num">Material</th>
            <th class="num">Variável</th>
            <th class="num">CM %</th>
            <th class="num">Sinais R$ 50</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($data['monthly'] as $ym => $m): ?>
          <tr>
            <td><?= e(substr($ym, 5, 2)) ?>/<?= e(substr($ym, 0, 4)) ?><?= $ym === '2026-12' ? ' <span class="be-tag warn">parcial</span>' : '' ?></td>
            <td class="num"><?= e(pbe_money($m['client_pix'], 2)) ?></td>
            <td class="num"><?= e(pbe_money($m['cielo'], 2)) ?></td>
            <td>
              <div class="be-bar" title="<?= e(pbe_money($m['revenue'], 2)) ?>"><i style="width:<?= $maxRevenue > 0 ? e(number_format(100 * $m['revenue'] / $maxRevenue, 1, '.', '')) : '0' ?>%"></i></div>
              <div class="be-small"><?= e(pbe_money($m['revenue'], 0)) ?></div>
            </td>
            <td class="num"><?= e(pbe_money($m['artists'], 2)) ?></td>
            <td class="num"><?= e(pbe_money($m['material'], 2)) ?></td>
            <td class="num"><?= e(pbe_money($m['variable'], 2)) ?></td>
            <td class="num"><?= e($m['cm_pct'] !== null ? pbe_num($m['cm_pct'], 1) . '%' : '—') ?></td>
            <td class="num"><?= e(number_format($m['dep50_n'], 0, ',', '.')) ?> <span class="be-small">(<?= e(pbe_money($m['dep50_amt'], 0)) ?>)</span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="be-small mt-2 mb-0">Receita total de 2026 até 24/12: <strong><?= e(pbe_money($tot['revenue'], 2)) ?></strong> (Pix clientes <?= e(pbe_money($tot['client_pix'], 2)) ?> + Cielo <?= e(pbe_money($tot['cielo'], 2)) ?>). Material total <?= e(pbe_money($mat['total'], 2)) ?> • repasses a tatuadores <?= e(pbe_money($art['total'], 2)) ?> • equipe (Deise) <?= e(pbe_money($art['team_total'], 2)) ?>.</p>
  </div>

  <div class="be-section card enter">
    <h2>De onde saiu cada número (e o que ainda está torto)</h2>
    <ul class="be-list">
      <li><strong>Base bruta:</strong> <?= e(number_format($data['rows_used'], 0, ',', '.')) ?> lançamentos da conta Santander via Pluggy, até <?= e(date('d/m/Y', strtotime($data['data_until']))) ?>.
        A planilha antiga do Santander (<code>planilhaExtratoSantander.xls</code>) foi ignorada para não duplicar jun–jul/2026. O PagBank tem só 19 linhas antigas e ficou fora da conta principal.</li>
      <li><strong>Receita:</strong> Pix de clientes (descrição “PIX RECEBIDO”, excluindo Cielo, Theo, Aline, Francielen e empresas não-clientes como Zippi, Bernardo Soluções, Reforma Total, C&A Vidros, Ferizolla, New Four, NSX e Ankh Tattoo) + Cielo.
        O Cielo já entra líquido de taxa; o extrato não mostra a taxa bruta do cartão.</li>
      <li><strong>Ticket:</strong> pareamento de sinal de R$ 50 com o próximo pagamento do mesmo CPF/CNPJ em até 90 dias; o ticket é o pagamento + R$ 50 (o sinal é abatido no pagamento, mas faz parte do valor total). Resultado: <?= e(number_format($t['matched_count'], 0, ',', '.')) ?> sessões, ticket médio <?= e(pbe_money($t['matched_avg'], 2)) ?>.
        Cross-check: receita total de 2026 ÷ <?= e(number_format($t['deposit_count'], 0, ',', '.')) ?> sinais = <?= e(pbe_money($t['revenue_per_deposit'], 2)) ?>; tabela oficial = R$ 799.</li>
      <li><strong>Limitação importante:</strong> <?= e(number_format($t['unmatched_deposits'], 0, ',', '.')) ?> sinais ficaram sem pagamento casado e <?= e(number_format($t['unmatched_payment_count'], 0, ',', '.')) ?> Pix ficaram sem sinal (<?= e(pbe_money($t['unmatched_payment_total'], 0)) ?>). Parte é sessão futura, pagamento no cartão/dinheiro, pomada ou pagamento parcial. Isso mexe no ticket, mas não muda a ordem de grandeza.</li>
      <li><strong>Materiais:</strong> lojas claras (Sensen, Electric Ink, DragoArt, AcoNasAgulhas, Tribo do Sol) = <?= e(pbe_money($mat['store_total'], 2)) ?>. Pix a pessoas físicas (Uedrison, Camilo, Edson, Edmara) = <?= e(pbe_money($mat['pf_total'], 2)) ?>. <strong>Confirmado pelo Daniel: tudo isso é material mesmo.</strong></li>
      <li><strong>Cartões de crédito:</strong> são dívidas pessoais, não do estúdio, e ficam fora do custo. O que é do estúdio foi pago via Pix/débito direto do Santander e já está no extrato.</li>
      <li><strong>Deise:</strong> R$ <?= e(number_format($art['team_total'], 2, ',', '.')) ?> em jan–abr/2026. Deixei fora de “artistas” (não aparece como tatuadora nos agendamentos) e sinalizei como equipe/atendimento. Em jun–nov o valor é zero.</li>
      <li><strong>Fixos:</strong> aluguel R$ 1.100 (Pix Joaquim variou de R$ 1.000 a R$ 1.200), água, luz do estúdio, internet, marketing real (média <?= e(pbe_money($fx['ads_recent_avg'], 2)) ?>/mês em jun–nov) e CNPJ/contador R$ 200/mês (valor novo; os R$ 600 de out/nov foram pontuais). Vivo, condomínio e luz do apartamento ficaram fora — total <?= e(pbe_money($fx['optional_total'], 2)) ?>/mês.</li>
      <li><strong>É o caixa do extrato, não o DRE contábil:</strong> não há provisão de imposto variável, depreciação de equipamento, 13º/férias, taxa de cartão detalhada nem reserva de manutenção. O break-even serve para decisão de caixa, não para fechar contabilidade.</li>
    </ul>
  </div>

  <div class="card be-footer">
    Página gerada em <?= e(date('d/m/Y H:i')) ?> • Fonte: plan_financeiro.bank_transactions • Login: <?= e($auth->currentUser()['name'] ?? '') ?>.
    <a href="<?= e(base_path('dashboard.php')) ?>">Voltar ao Financeiro</a>
  </div>

<?php endif; ?>
</div>
<?php if ($data !== null): ?>
<script>
(function () {
  var ids = ['calc_ticket', 'calc_var', 'calc_fixed', 'calc_prolabore', 'calc_extras'];
  var avgRevenue = <?= json_encode((float) $recent['avg']['revenue']) ?>;
  function money(v) {
    return 'R$ ' + Number(v).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function val(id) {
    var el = document.getElementById(id);
    var n = parseFloat(String(el.value).replace(',', '.'));
    return isFinite(n) ? n : 0;
  }
  function calc() {
    var ticket = val('calc_ticket');
    var varPct = val('calc_var');
    var fixed = val('calc_fixed');
    var prolabore = val('calc_prolabore');
    var extras = val('calc_extras');
    var totalFixed = fixed + prolabore + extras;
    var cmRatio = 1 - (varPct / 100);
    var cm = ticket * cmRatio;
    var beRev = cmRatio > 0 ? totalFixed / cmRatio : 0;
    var beSess = cm > 0 ? totalFixed / cm : 0;
    var folga = avgRevenue - beRev;
    document.getElementById('calc_be_rev').textContent = cmRatio > 0 ? money(beRev) : '—';
    document.getElementById('calc_be_sess').textContent = cm > 0 ? beSess.toLocaleString('pt-BR', { maximumFractionDigits: 1 }) : '—';
    document.getElementById('calc_folga').textContent = cmRatio > 0 ? money(folga) : '—';
    document.getElementById('calc_folga').style.color = folga >= 0 ? '#15803d' : '#be123c';
  }
  ids.forEach(function (id) {
    var el = document.getElementById(id);
    if (el) { el.addEventListener('input', calc); el.addEventListener('change', calc); }
  });
  calc();
})();
</script>
<?php endif; ?>
</body>
</html>
