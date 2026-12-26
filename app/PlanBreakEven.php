<?php
declare(strict_types=1);

/**
 * Calcula o ponto de equilíbrio do estúdio a partir do extrato do Plan Financeiro.
 *
 * Fonte: plan_financeiro.bank_transactions, somente a importação Pluggy do
 * Santander ("Meu Pluggy - Banco Santander"). A planilha antiga do Santander
 * (planilhaExtratoSantander.xls) foi ignorada de propósito para não contar os
 * lançamentos de jun-jul/2026 duas vezes.
 *
 * As classificações de lojas/artistas são feitas por descrição + categorias do
 * Plan. Onde o Plan classifica Pix de pessoa física como "Materiais" (Camilo,
 * Uedrison, Edson, Edmara), o valor entra em Materiais, mas fica separado e
 * sinalizado na tela para revisão.
 */
function pbe_compute(PDO $pdo): array
{
    $sql = "SELECT id, transaction_date, direction, amount, description, movement_type, category_id, raw_json
            FROM bank_transactions
            WHERE source_file = 'Meu Pluggy - Banco Santander'
            ORDER BY transaction_date, id";
    $stmt = $pdo->query($sql);
    $rawRows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    $nonClientWords = [
        'CIELO', 'THEO AUGUSTO', 'ALINE LEITE', 'FRANCIELEN',
        'BERNARDO SOLUCOES', 'ZIPPI SOLUCOES', 'REFORMA TOTAL',
        'C A DE OLIVEIRA VIDROS', 'FERIZOLLA', 'NEW FOUR MARKETING',
        'NSX BRASIL', 'ANKH TATTOO STUDIO',
    ];
    $artistPatterns = [
        'Theo Augusto' => ['THEO AUGUSTO'],
        'Aline Leite' => ['ALINE LEITE'],
        'Fernando de Oliveira Diz' => ['FERNANDO DE OLIVEIRA DIZ'],
        'Kayo Henrique' => ['KAYO HENRIQUE'],
    ];
    $teamPatterns = [
        'Deise Barbosa' => ['DEISE BARBOSA'],
    ];
    $storePatterns = [
        'Sensen Tattoo' => ['SENSEN', 'SENSENTATTOOL'],
        'Electric Ink' => ['ELECTRIC INK'],
        'DragoArt Tattoo' => ['DRAGOART'],
        'AcoNasAgulhas' => ['ACONASAGULHAS'],
        'Tribo do Sol Tattoo' => ['TRIBO DO SOL'],
    ];
    $materialPfPatterns = [
        'Jose Uedrison Alves' => ['UEDRISON'],
        'Camilo Pedro Sanchez' => ['CAMILO PEDRO'],
        'Edson Nonato' => ['EDSON NONATO'],
        'Edmara Baltazar' => ['EDMARA BALTAZAR'],
    ];

    $matchAny = static function (string $dn, array $patterns): ?string {
        foreach ($patterns as $name => $needles) {
            foreach ($needles as $needle) {
                if (str_contains($dn, $needle)) {
                    return $name;
                }
            }
        }
        return null;
    };

    $rows = [];
    $dates = [];
    foreach ($rawRows as $row) {
        $dn = strtoupper(preg_replace('/\s+/', ' ', trim((string) ($row['description'] ?? ''))));
        $amt = (float) $row['amount'];
        $date = (string) $row['transaction_date'];
        $ym = substr($date, 0, 7);
        $direction = (string) $row['direction'];

        $payerDoc = '';
        $payerName = '';
        if ($direction === 'credit' && !empty($row['raw_json'])) {
            $raw = json_decode((string) $row['raw_json'], true);
            if (is_array($raw)) {
                $payerDoc = (string) ($raw['paymentData']['payer']['documentNumber']['value'] ?? '');
                $payerName = (string) ($raw['paymentData']['payer']['name'] ?? '');
            }
        }
        $displayName = trim($payerName);
        if ($displayName === '') {
            $rawDesc = trim((string) ($row['description'] ?? ''));
            $displayName = $direction === 'credit'
                ? trim(preg_replace('/^PIX RECEBIDO\s*/i', '', $rawDesc) ?? $rawDesc)
                : trim(preg_replace('/^PIX ENVIADO\s*/i', '', $rawDesc) ?? $rawDesc);
        }

        $isClientPix = false;
        if ($direction === 'credit' && str_starts_with($dn, 'PIX RECEBIDO')) {
            $isClientPix = true;
            foreach ($nonClientWords as $word) {
                if (str_contains($dn, $word)) {
                    $isClientPix = false;
                    break;
                }
            }
        }
        $isCielo = $direction === 'credit'
            && str_starts_with($dn, 'PIX RECEBIDO')
            && str_contains($dn, 'CIELO');

        $artist = null;
        $team = null;
        $store = null;
        $materialPf = null;
        if ($direction === 'debit') {
            $artist = $matchAny($dn, $artistPatterns);
            $team = $matchAny($dn, $teamPatterns);
            $store = $matchAny($dn, $storePatterns);
            $materialPf = $matchAny($dn, $materialPfPatterns);
        }

        $rows[] = [
            'id' => (int) $row['id'],
            'date' => $date,
            'ym' => $ym,
            'direction' => $direction,
            'amount' => $amt,
            'description' => (string) ($row['description'] ?? ''),
            'party_name' => $displayName,
            'dn' => $dn,
            'payer_doc' => preg_replace('/\D/', '', $payerDoc),
            'client_pix' => $isClientPix,
            'cielo' => $isCielo,
            'artist' => $artist,
            'team' => $team,
            'store' => $store,
            'material_pf' => $materialPf,
            'material' => $store !== null || $materialPf !== null,
        ];
        $dates[] = $date;
    }

    $monthOrder = [];
    foreach ($rows as $r) {
        $ym = $r['ym'];
        if ($ym >= '2026-01') {
            $monthOrder[$ym] = true;
        }
    }
    $monthOrder = array_keys($monthOrder);
    sort($monthOrder);
    if (!$monthOrder) {
        $monthOrder = [date('Y-m')];
    }

    $monthly = [];
    foreach ($monthOrder as $ym) {
        $key = 'ym:' . $ym;
        $monthly[$ym] = [
            'ym' => $ym,
            'client_pix' => 0.0,
            'cielo' => 0.0,
            'revenue' => 0.0,
            'artists' => 0.0,
            'team' => 0.0,
            'material' => 0.0,
            'store' => 0.0,
            'material_pf' => 0.0,
            'variable' => 0.0,
            'ads' => 0.0,
            'dep50_n' => 0,
            'dep50_amt' => 0.0,
            'client_n' => 0,
            'artist_detail' => [],
            'store_detail' => [],
            'material_pf_detail' => [],
        ];
    }
    foreach ($rows as $r) {
        $ym = $r['ym'];
        if (!isset($monthly[$ym])) {
            continue;
        }
        $m = &$monthly[$ym];
        if ($r['client_pix']) {
            $m['client_pix'] += $r['amount'];
            $m['client_n']++;
            if (abs($r['amount'] - 50) < 0.005) {
                $m['dep50_n']++;
                $m['dep50_amt'] += $r['amount'];
            }
        }
        if ($r['cielo']) {
            $m['cielo'] += $r['amount'];
        }
        if ($r['artist'] !== null) {
            $m['artists'] += $r['amount'];
            $m['artist_detail'][$r['artist']] = ($m['artist_detail'][$r['artist']] ?? 0) + $r['amount'];
        }
        if ($r['team'] !== null) {
            $m['team'] += $r['amount'];
        }
        if ($r['store'] !== null) {
            $m['material'] += $r['amount'];
            $m['store'] += $r['amount'];
            $m['store_detail'][$r['store']] = ($m['store_detail'][$r['store']] ?? 0) + $r['amount'];
        }
        if ($r['material_pf'] !== null) {
            $m['material'] += $r['amount'];
            $m['material_pf'] += $r['amount'];
            $m['material_pf_detail'][$r['material_pf']] = ($m['material_pf_detail'][$r['material_pf']] ?? 0) + $r['amount'];
        }
        if ($r['direction'] === 'debit' && (str_contains($r['dn'], 'FACEBOOK') || str_contains($r['dn'], 'GOOGLE'))) {
            $m['ads'] += $r['amount'];
        }
        unset($m);
    }
    foreach ($monthly as &$m) {
        $m['revenue'] = round($m['client_pix'] + $m['cielo'], 2);
        $m['variable'] = round($m['artists'] + $m['material'], 2);
        $m['cm'] = round($m['revenue'] - $m['variable'], 2);
        $m['cm_pct'] = $m['revenue'] > 0 ? round(100 * $m['cm'] / $m['revenue'], 2) : null;
        foreach (['client_pix','cielo','artists','team','material','store','material_pf','variable','ads','dep50_amt','revenue','cm'] as $f) {
            $m[$f] = round((float) $m[$f], 2);
        }
    }
    unset($m);

    // 2026 client Pix (used for ticket)
    $clientPix2026 = array_values(array_filter($rows, static function (array $r): bool {
        return $r['client_pix'] && $r['date'] >= '2026-01-01';
    }));
    $clientTotal = 0.0;
    $depositCount = 0;
    $depositTotal = 0.0;
    $amountGroups = [];
    foreach ($clientPix2026 as $r) {
        $clientTotal += $r['amount'];
        $amtKey = number_format($r['amount'], 2, '.', '');
        if (!isset($amountGroups[$amtKey])) {
            $amountGroups[$amtKey] = ['amount' => $r['amount'], 'n' => 0, 'total' => 0.0];
        }
        $amountGroups[$amtKey]['n']++;
        $amountGroups[$amtKey]['total'] += $r['amount'];
        if (abs($r['amount'] - 50) < 0.005) {
            $depositCount++;
            $depositTotal += $r['amount'];
        }
    }
    $amountGroups = array_values($amountGroups);
    usort($amountGroups, static function (array $a, array $b): int {
        return [$b['n'], $b['amount']] <=> [$a['n'], $a['amount']];
    });
    $topAmounts = array_slice($amountGroups, 0, 14);
    foreach ($topAmounts as &$g) {
        $g['share_value'] = $clientTotal > 0 ? round(100 * $g['total'] / $clientTotal, 2) : 0;
        $g['share_count'] = count($clientPix2026) > 0 ? round(100 * $g['n'] / count($clientPix2026), 2) : 0;
    }
    unset($g);

    // Matching deposit R$ 50 -> closing payment (same payer, up to 90 days)
    $groups = [];
    foreach ($clientPix2026 as $r) {
        $key = $r['payer_doc'] !== ''
            ? $r['payer_doc']
            : 'NOME:' . trim(preg_replace('/[^A-Z ]/', '', str_replace('PIX RECEBIDO', '', $r['dn'])) ?? '');
        $groups[$key][] = $r;
    }
    $sessions = [];
    $unmatchedPayments = [];
    $unmatchedDeposits = 0;
    foreach ($groups as $items) {
        usort($items, static function (array $a, array $b): int {
            return [$a['date'], $a['id']] <=> [$b['date'], $b['id']];
        });
        $openDeposits = [];
        foreach ($items as $r) {
            if (abs($r['amount'] - 50) < 0.005) {
                $openDeposits[] = $r;
                continue;
            }
            $matchIndex = null;
            foreach ($openDeposits as $i => $dep) {
                $days = (int) floor((strtotime($r['date']) - strtotime($dep['date'])) / 86400);
                if ($days >= 0 && $days <= 90) {
                    $matchIndex = $i;
                    break;
                }
            }
            if ($matchIndex !== null) {
                array_splice($openDeposits, $matchIndex, 1);
                $sessions[] = [
                    'date' => $r['date'],
                    'gross' => $r['amount'] + 50.0,
                ];
            } else {
                $unmatchedPayments[] = $r;
            }
        }
        $unmatchedDeposits += count($openDeposits);
    }
    $grossValues = array_map(static fn(array $s): float => $s['gross'], $sessions);
    sort($grossValues);
    $matchedCount = count($grossValues);
    $ticketAvg = $matchedCount > 0 ? round(array_sum($grossValues) / $matchedCount, 2) : 0.0;
    $ticketMedian = 0.0;
    if ($matchedCount > 0) {
        $mid = intdiv($matchedCount, 2);
        $ticketMedian = $matchedCount % 2 === 0
            ? round(($grossValues[$mid - 1] + $grossValues[$mid]) / 2, 2)
            : round($grossValues[$mid], 2);
    }
    $unmatchedPaymentsTotal = 0.0;
    foreach ($unmatchedPayments as $r) {
        $unmatchedPaymentsTotal += $r['amount'];
    }

    // 2026 totals and breakdowns
    $totals = [
        'client_pix' => 0.0, 'cielo' => 0.0, 'revenue' => 0.0,
        'artists' => 0.0, 'team' => 0.0, 'material' => 0.0, 'store' => 0.0, 'material_pf' => 0.0,
    ];
    $artistBreakdown = [];
    $storeBreakdown = [];
    $materialPfBreakdown = [];
    $artistCounts = [];
    $storeCounts = [];
    $materialPfCounts = [];
    foreach ($rows as $r) {
        if ($r['date'] < '2026-01-01') {
            continue;
        }
        if ($r['client_pix']) {
            $totals['client_pix'] += $r['amount'];
        }
        if ($r['cielo']) {
            $totals['cielo'] += $r['amount'];
        }
        if ($r['artist'] !== null) {
            $totals['artists'] += $r['amount'];
            $artistBreakdown[$r['artist']] = ($artistBreakdown[$r['artist']] ?? 0) + $r['amount'];
            $artistCounts[$r['artist']] = ($artistCounts[$r['artist']] ?? 0) + 1;
        }
        if ($r['team'] !== null) {
            $totals['team'] += $r['amount'];
        }
        if ($r['store'] !== null) {
            $totals['material'] += $r['amount'];
            $totals['store'] += $r['amount'];
            $storeBreakdown[$r['store']] = ($storeBreakdown[$r['store']] ?? 0) + $r['amount'];
            $storeCounts[$r['store']] = ($storeCounts[$r['store']] ?? 0) + 1;
        }
        if ($r['material_pf'] !== null) {
            $totals['material'] += $r['amount'];
            $totals['material_pf'] += $r['amount'];
            $materialPfBreakdown[$r['material_pf']] = ($materialPfBreakdown[$r['material_pf']] ?? 0) + $r['amount'];
            $materialPfCounts[$r['material_pf']] = ($materialPfCounts[$r['material_pf']] ?? 0) + 1;
        }
    }
    $totals['revenue'] = round($totals['client_pix'] + $totals['cielo'], 2);
    foreach ($totals as $k => $v) {
        $totals[$k] = round((float) $v, 2);
    }
    $breakdownRows = static function (array $amounts, array $counts): array {
        $out = [];
        foreach ($amounts as $name => $value) {
            $out[] = ['name' => $name, 'value' => round((float) $value, 2), 'count' => (int) ($counts[$name] ?? 0)];
        }
        usort($out, static fn(array $a, array $b): int => $b['value'] <=> $a['value']);
        return $out;
    };
    $artistBreakdownRows = $breakdownRows($artistBreakdown, $artistCounts);
    $storeBreakdownRows = $breakdownRows($storeBreakdown, $storeCounts);
    $materialPfBreakdownRows = $breakdownRows($materialPfBreakdown, $materialPfCounts);

    // Fixed costs
    $adsMonths = [];
    foreach ($monthOrder as $ym) {
        $adsMonths[$ym] = round($monthly[$ym]['ads'], 2);
    }
    $recentMonths = [];
    for ($m = 6; $m <= 11; $m++) {
        $recentMonths[] = sprintf('2026-%02d', $m);
    }
    $yearMonths = [];
    for ($m = 1; $m <= 11; $m++) {
        $yearMonths[] = sprintf('2026-%02d', $m);
    }
    $adsRecentAvg = round(array_sum(array_map(static fn(string $ym): float => $adsMonths[$ym], $recentMonths)) / count($recentMonths), 2);

    $fixedItems = [
        ['name' => 'Aluguel estúdio', 'value' => 1100.00, 'source' => 'Regra recorrente; Pix ao Joaquim: R$ 1.000 (jun–out), R$ 1.200 (nov), R$ 1.100 (dez).', 'included' => true],
        ['name' => 'Água (Sabesp)', 'value' => 163.96, 'source' => 'Regra recorrente / fatura 12/2026.', 'included' => true],
        ['name' => 'Luz estúdio (Enel)', 'value' => 33.18, 'source' => 'Regra recorrente "Enel Estúdio".', 'included' => true],
        ['name' => 'Internet estúdio', 'value' => 99.99, 'source' => 'Regra recorrente.', 'included' => true],
        ['name' => 'Marketing (Meta + Google)', 'value' => $adsRecentAvg, 'source' => 'Média real paga no extrato em jun–nov/2026 (não a regra de R$ 700).', 'included' => true],
        ['name' => 'CNPJ / contador', 'value' => 200.00, 'source' => 'Valor informado pelo Daniel em 25/12/2026. Os R$ 600 lançados em out/nov/2026 foram pontuais.', 'included' => true],
    ];
    $fixedTotal = 0.0;
    foreach ($fixedItems as $item) {
        if ($item['included']) {
            $fixedTotal += $item['value'];
        }
    }
    $fixedTotal = round($fixedTotal, 2);
    $optionalFixed = [
        ['name' => 'Vivo / telefone', 'value' => 238.14, 'note' => 'Nov/2026; o Plan classifica como Moradia. Pode ser telefone do estúdio — confirmar.'],
        ['name' => 'Condomínio', 'value' => 303.71, 'note' => 'Nov/2026; provavelmente apartamento (pessoal), não estúdio.'],
        ['name' => 'Luz apartamento', 'value' => 216.84, 'note' => 'Nov/2026; pessoal.'],
    ];
    $optionalTotal = round(array_sum(array_column($optionalFixed, 'value')), 2);

    $prolabore = 8000.00;
    $fantasmas = 2000.00;

    $periodMetrics = static function (array $monthsList) use ($monthly, $fixedTotal, $ticketAvg, $prolabore, $fantasmas): array {
        $count = count($monthsList);
        $sum = [
            'client_pix' => 0.0, 'cielo' => 0.0, 'revenue' => 0.0,
            'artists' => 0.0, 'material' => 0.0, 'variable' => 0.0,
            'store' => 0.0, 'material_pf' => 0.0,
            'dep50' => 0,
        ];
        foreach ($monthsList as $ym) {
            $m = $monthly[$ym];
            $sum['client_pix'] += $m['client_pix'];
            $sum['cielo'] += $m['cielo'];
            $sum['revenue'] += $m['revenue'];
            $sum['artists'] += $m['artists'];
            $sum['material'] += $m['material'];
            $sum['variable'] += $m['variable'];
            $sum['store'] += $m['store'];
            $sum['material_pf'] += $m['material_pf'];
            $sum['dep50'] += $m['dep50_n'];
        }
        $avg = [];
        foreach ($sum as $k => $v) {
            $avg[$k] = $k === 'dep50' ? round($v / $count, 2) : round($v / $count, 2);
        }
        $cmRatio = $avg['revenue'] > 0 ? ($avg['revenue'] - $avg['variable']) / $avg['revenue'] : 0.0;
        $varRatio = $avg['revenue'] > 0 ? $avg['variable'] / $avg['revenue'] : 0.0;
        $artistRatio = $avg['revenue'] > 0 ? $avg['artists'] / $avg['revenue'] : 0.0;
        $materialRatio = $avg['revenue'] > 0 ? $avg['material'] / $avg['revenue'] : 0.0;

        $scenarios = [];
        $scenarioDefs = [
            ['name' => 'Operacional (sem pró-labore)', 'fixed_total' => $fixedTotal],
            ['name' => 'Com pró-labore de R$ 8.000', 'fixed_total' => $fixedTotal + $prolabore],
            ['name' => 'Pró-labore + R$ 2.000 "fantasmas"', 'fixed_total' => $fixedTotal + $prolabore + $fantasmas],
        ];
        foreach ($scenarioDefs as $def) {
            $beRevenue = $cmRatio > 0 ? $def['fixed_total'] / $cmRatio : null;
            $beSessions = ($beRevenue !== null && $ticketAvg > 0) ? $beRevenue / $ticketAvg : null;
            $scenarios[] = [
                'name' => $def['name'],
                'fixed_total' => round($def['fixed_total'], 2),
                'be_revenue' => $beRevenue !== null ? round($beRevenue, 2) : null,
                'be_sessions' => $beSessions !== null ? round($beSessions, 2) : null,
                'margin_vs_avg' => ($beRevenue !== null) ? round($avg['revenue'] - $beRevenue, 2) : null,
                'margin_pct' => ($beRevenue !== null && $beRevenue > 0) ? round(100 * ($avg['revenue'] - $beRevenue) / $beRevenue, 1) : null,
            ];
        }

        return [
            'months' => $monthsList,
            'month_count' => $count,
            'avg' => $avg,
            'cm_ratio' => $cmRatio,
            'var_ratio' => $varRatio,
            'cm_pct' => round(100 * $cmRatio, 2),
            'var_pct' => round(100 * $varRatio, 2),
            'per_session' => [
                'ticket' => $ticketAvg,
                'artist' => round($ticketAvg * $artistRatio, 2),
                'material' => round($ticketAvg * $materialRatio, 2),
                'variable' => round($ticketAvg * $varRatio, 2),
                'contribution' => round($ticketAvg * $cmRatio, 2),
            ],
            'scenarios' => $scenarios,
        ];
    };

    $recent = $periodMetrics($recentMonths);
    $year = $periodMetrics($yearMonths);

    // Key amount stats
    $amountKey = [];
    foreach ($amountGroups as $g) {
        $amountKey[number_format($g['amount'], 2, '.', '')] = $g;
    }
    $key50 = $amountKey['50.00'] ?? ['n' => 0, 'total' => 0.0];
    $key750 = $amountKey['750.00'] ?? ['n' => 0, 'total' => 0.0];
    $key1150 = $amountKey['1150.00'] ?? ['n' => 0, 'total' => 0.0];
    $combined7501150 = [
        'n' => $key750['n'] + $key1150['n'],
        'total' => round($key750['total'] + $key1150['total'], 2),
    ];

    $dataUntil = $dates ? max($dates) : null;
    $dataFrom = $dates ? min($dates) : null; // includes 2025; page shows 2026 analysis
    $rowsUsed = count($rows);

    return [
        'rows_used' => $rowsUsed,
        'data_until' => $dataUntil,
        'month_order' => $monthOrder,
        'monthly' => $monthly,
        'rows' => $rows,
        'totals' => $totals,
        'ticket' => [
            'client_count' => count($clientPix2026),
            'client_total' => round($clientTotal, 2),
            'deposit_count' => $depositCount,
            'deposit_total' => round($depositTotal, 2),
            'matched_count' => $matchedCount,
            'matched_avg' => $ticketAvg,
            'matched_median' => $ticketMedian,
            'matched_total_gross' => round(array_sum($grossValues), 2),
            'unmatched_deposits' => $unmatchedDeposits,
            'unmatched_payment_count' => count($unmatchedPayments),
            'unmatched_payment_total' => round($unmatchedPaymentsTotal, 2),
            'revenue_per_deposit' => $depositCount > 0 ? round($totals['revenue'] / $depositCount, 2) : 0.0,
            'top_amounts' => $topAmounts,
            'top_amounts_share_value_50' => $clientTotal > 0 ? round(100 * $key50['total'] / $clientTotal, 2) : 0,
            'top_amounts_share_count_50' => count($clientPix2026) > 0 ? round(100 * $key50['n'] / count($clientPix2026), 2) : 0,
            'key_50' => $key50,
            'key_750' => $key750,
            'key_1150' => $key1150,
            'combined_750_1150' => $combined7501150,
            'combined_share_value' => $clientTotal > 0 ? round(100 * $combined7501150['total'] / $clientTotal, 2) : 0,
        ],
        'material' => [
            'store_total' => $totals['store'],
            'pf_total' => $totals['material_pf'],
            'total' => $totals['material'],
            'share_revenue' => $totals['revenue'] > 0 ? round(100 * $totals['material'] / $totals['revenue'], 2) : 0,
            'store_breakdown' => $storeBreakdownRows,
            'pf_breakdown' => $materialPfBreakdownRows,
        ],
        'artists' => [
            'total' => $totals['artists'],
            'share_revenue' => $totals['revenue'] > 0 ? round(100 * $totals['artists'] / $totals['revenue'], 2) : 0,
            'breakdown' => $artistBreakdownRows,
            'team_total' => $totals['team'],
        ],
        'fixed' => [
            'items' => $fixedItems,
            'total' => $fixedTotal,
            'ads_recent_avg' => $adsRecentAvg,
            'ads_months' => $adsMonths,
            'optional' => $optionalFixed,
            'optional_total' => $optionalTotal,
            'prolabore' => $prolabore,
            'fantasmas' => $fantasmas,
        ],
        'periods' => [
            'recent' => $recent,
            'year' => $year,
        ],
    ];
}

function pbe_money(float $value, int $decimals = 2): string
{
    return 'R$ ' . number_format($value, $decimals, ',', '.');
}

function pbe_num(float $value, int $decimals = 1): string
{
    return number_format($value, $decimals, ',', '.');
}
