<?php
declare(strict_types=1);

session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$role = (string)($_SESSION['role'] ?? '');
if (!in_array($role, ['admin_agriculturist', 'admin', 'municipal_agriculturist'], true)) {
    http_response_code(403);
    exit('Forbidden: Only Admin or Municipal Agriculturist accounts can export financial reports.');
}

require_once __DIR__ . '/db.php';

$generatedBy = (string)($_SESSION['full_name'] ?? 'OMAg Labo Administrator');
$generatedAt = date('F d, Y h:i A');

function tableCols(PDO $pdo, string $table): array
{
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
        return [];
    }
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        $cols = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!empty($row['Field'])) {
                $cols[(string)$row['Field']] = true;
            }
        }
        return $cols;
    } catch (Throwable $e) {
        return [];
    }
}

function firstCol(array $cols, array $candidates, string $alias, string $fallback): string
{
    foreach ($candidates as $c) {
        if (isset($cols[$c])) {
            return "`{$alias}`.`{$c}`";
        }
    }
    return $fallback;
}

$bCols  = tableCols($pdo, 'seed_batches');
$dCols  = tableCols($pdo, 'distributions');
$vCols  = tableCols($pdo, 'seed_varieties');
$fCols  = tableCols($pdo, 'farmers');
$brCols = tableCols($pdo, 'barangays');

// 1. Seed Batch Inventory & Valuation
$lotExpr       = firstCol($bCols, ['lot_number', 'batch_code'], 'b', "CONCAT('LOT-', `b`.`id`)");
$varExpr       = firstCol($bCols, ['variety_code', 'variety_name'], 'b', "'N/A'");
$classExpr     = !empty($vCols)
    ? 'COALESCE(' . firstCol($vCols, ['seed_class', 'category', 'type'], 'v', 'NULL') . ', ' . firstCol($bCols, ['seed_class', 'seed_type'], 'b', "'Inbred'") . ')'
    : firstCol($bCols, ['seed_class', 'seed_type'], 'b', "'Inbred'");
$initBagsExpr  = firstCol($bCols, ['initial_bags', 'total_bags', 'bags_received'], 'b', '0');
$remBagsExpr   = firstCol($bCols, ['bags_remaining', 'remaining_bags'], 'b', '0');
$unitCostExpr  = firstCol($bCols, ['unit_cost', 'cost_per_bag', 'price_per_bag', 'subsidy_per_bag'], 'b', '0');
$statusExpr    = firstCol($bCols, ['viability_status', 'status'], 'b', "'Active'");

$batchJoin = (!empty($vCols) && isset($bCols['variety_code']) && isset($vCols['variety_code']))
    ? "LEFT JOIN `seed_varieties` `v` ON `v`.`variety_code` = `b`.`variety_code`"
    : '';

$batches = [];
if (!empty($bCols)) {
    $sqlBatches = "
        SELECT
            `b`.`id`,
            {$lotExpr} AS lot_number,
            {$varExpr} AS variety_code,
            {$classExpr} AS seed_class,
            {$initBagsExpr} AS initial_bags,
            {$remBagsExpr} AS bags_remaining,
            {$unitCostExpr} AS unit_cost,
            {$statusExpr} AS viability_status
        FROM `seed_batches` `b`
        {$batchJoin}
        ORDER BY `b`.`id` DESC
    ";
    $batches = $pdo->query($sqlBatches)->fetchAll(PDO::FETCH_ASSOC);
}

// Disbursed bags per batch from distributions
$disbursedByBatch = [];
if (!empty($dCols) && isset($dCols['batch_id'])) {
    $dBagsExpr = firstCol($dCols, ['bags_released', 'bags_issued', 'bags'], 'd', '0');
    $dAreaExpr = firstCol($dCols, ['area_covered_ha', 'area_ha'], 'd', '0');
    $stmtDisb = $pdo->query("
        SELECT
            `d`.`batch_id`,
            COALESCE(SUM({$dBagsExpr}), 0) AS released_bags,
            COALESCE(SUM({$dAreaExpr}), 0) AS covered_ha,
            COUNT(*) AS tx_count
        FROM `distributions` `d`
        GROUP BY `d`.`batch_id`
    ");
    foreach ($stmtDisb->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $disbursedByBatch[(int)$r['batch_id']] = $r;
    }
}

$totals = [
    'hybrid_disbursed_php' => 0.0,
    'inbred_disbursed_php' => 0.0,
    'hybrid_stock_php'     => 0.0,
    'inbred_stock_php'     => 0.0,
    'total_released_bags'  => 0,
    'total_remaining_bags' => 0,
    'total_area_ha'        => 0.0,
];

foreach ($batches as &$b) {
    $bid       = (int)$b['id'];
    $unitCost  = (float)$b['unit_cost'];
    $remBags   = (int)$b['bags_remaining'];
    $initBags  = (int)$b['initial_bags'];
    $relBags   = isset($disbursedByBatch[$bid])
        ? (int)$disbursedByBatch[$bid]['released_bags']
        : max(0, $initBags - $remBags);
    $areaHa    = isset($disbursedByBatch[$bid]) ? (float)$disbursedByBatch[$bid]['covered_ha'] : 0.0;

    // Fallback DA RCEF/RFO5 standard reference valuation if unit_cost column is 0
    $isHybrid = stripos((string)$b['seed_class'], 'hybrid') !== false;
    if ($unitCost <= 0) {
        $unitCost = $isHybrid ? 5000.00 : 1520.00;
    }

    $disbursedVal = $relBags * $unitCost;
    $stockVal     = $remBags * $unitCost;

    $b['effective_unit_cost'] = $unitCost;
    $b['released_bags']       = $relBags;
    $b['covered_ha']          = $areaHa;
    $b['disbursed_value']     = $disbursedVal;
    $b['stock_value']         = $stockVal;

    if ($isHybrid) {
        $totals['hybrid_disbursed_php'] += $disbursedVal;
        $totals['hybrid_stock_php']     += $stockVal;
    } else {
        $totals['inbred_disbursed_php'] += $disbursedVal;
        $totals['inbred_stock_php']     += $stockVal;
    }
    $totals['total_released_bags']  += $relBags;
    $totals['total_remaining_bags'] += $remBags;
    $totals['total_area_ha']        += $areaHa;
}
unset($b);

$grandDisbursed = $totals['hybrid_disbursed_php'] + $totals['inbred_disbursed_php'];
$grandStock     = $totals['hybrid_stock_php'] + $totals['inbred_stock_php'];

// 2. Top Barangays by Disbursed Bags & Area
$barangaySummary = [];
if (!empty($dCols) && !empty($fCols) && !empty($brCols) && isset($dCols['farmer_id'], $fCols['barangay_id'])) {
    $brNameExpr = firstCol($brCols, ['barangay_name', 'name'], 'br', "'Unknown'");
    $dBagsExpr  = firstCol($dCols, ['bags_released', 'bags_issued', 'bags'], 'd', '0');
    $dAreaExpr  = firstCol($dCols, ['area_covered_ha', 'area_ha'], 'd', '0');
    $stmtBrgy = $pdo->query("
        SELECT
            {$brNameExpr} AS barangay_name,
            COUNT(DISTINCT `d`.`farmer_id`) AS farmers_served,
            COALESCE(SUM({$dBagsExpr}), 0) AS bags_released,
            COALESCE(SUM({$dAreaExpr}), 0) AS area_ha
        FROM `distributions` `d`
        INNER JOIN `farmers` `f` ON `f`.`id` = `d`.`farmer_id`
        INNER JOIN `barangays` `br` ON `br`.`id` = `f`.`barangay_id`
        GROUP BY `br`.`id`, {$brNameExpr}
        ORDER BY bags_released DESC, area_ha DESC
        LIMIT 15
    ");
    $barangaySummary = $stmtBrgy->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <title>OMAg Labo — Rice Seed Financial &amp; Subsidy Report</title>
  <style>
    @page {
      size: A4 portrait;
      margin: 14mm 14mm 16mm 14mm;
    }
    * { box-sizing: border-box; }
    body {
      font-family: Arial, Helvetica, sans-serif;
      color: #0f172a;
      margin: 0;
      padding: 0;
      font-size: 11px;
      line-height: 1.45;
      background: #f8fafc;
    }
    .toolbar {
      background: #0f172a;
      color: #ffffff;
      padding: 10px 18px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
    }
    .toolbar button, .toolbar a {
      background: #0f766e;
      color: #ffffff;
      border: none;
      padding: 7px 14px;
      border-radius: 6px;
      font-size: 12px;
      font-weight: bold;
      cursor: pointer;
      text-decoration: none;
    }
    .toolbar a.secondary {
      background: #334155;
    }
    .page {
      max-width: 820px;
      margin: 16px auto;
      background: #ffffff;
      padding: 24px 28px;
      border: 1px solid #cbd5e1;
    }
    .header {
      border-bottom: 2px solid #0f766e;
      padding-bottom: 12px;
      margin-bottom: 16px;
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
    }
    .header h1 {
      margin: 2px 0 4px 0;
      font-size: 18px;
      color: #042f2e;
    }
    .sub-agency {
      font-size: 10px;
      text-transform: uppercase;
      letter-spacing: 0.06em;
      color: #475569;
      font-weight: bold;
    }
    .meta {
      text-align: right;
      font-size: 10px;
      color: #475569;
    }
    .kpi-grid {
      display: grid;
      grid-template-columns: repeat(4, 1fr);
      gap: 10px;
      margin-bottom: 18px;
    }
    .kpi {
      border: 1px solid #cbd5e1;
      border-radius: 6px;
      padding: 10px;
      background: #f8fafc;
    }
    .kpi-label {
      font-size: 9px;
      font-weight: bold;
      text-transform: uppercase;
      color: #475569;
    }
    .kpi-val {
      font-size: 14px;
      font-weight: bold;
      color: #0f172a;
      margin-top: 4px;
    }
    .kpi-sub {
      font-size: 9px;
      color: #64748b;
      margin-top: 2px;
    }
    h2 {
      font-size: 12px;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: #042f2e;
      margin: 18px 0 8px 0;
      border-left: 3px solid #0f766e;
      padding-left: 8px;
    }
    table {
      width: 100%;
      border-collapse: collapse;
      margin-bottom: 14px;
      font-size: 10px;
    }
    th, td {
      border: 1px solid #cbd5e1;
      padding: 6px 8px;
      text-align: left;
    }
    th {
      background: #f1f5f9;
      font-weight: bold;
      color: #1e293b;
    }
    .num { text-align: right; font-variant-numeric: tabular-nums; }
    .total-row td {
      background: #f0fdfa;
      font-weight: bold;
      border-top: 2px solid #0f766e;
    }
    .signatories {
      margin-top: 34px;
      display: grid;
      grid-template-columns: repeat(2, 1fr);
      gap: 40px;
      font-size: 10px;
    }
    .sig-line {
      border-top: 1px solid #334155;
      margin-top: 32px;
      padding-top: 4px;
      font-weight: bold;
    }
    @media print {
      body { background: #ffffff; }
      .toolbar { display: none !important; }
      .page {
        margin: 0;
        padding: 0;
        border: none;
        max-width: 100%;
      }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <div><strong>OMAg Labo Financial Report Preview</strong> &mdash; Ready for PDF Export</div>
    <div style="display:flex; gap:8px;">
      <a href="admin_dashboard.php" class="secondary">&larr; Back to Dashboard</a>
      <button type="button" onclick="window.print()">Save / Download PDF</button>
    </div>
  </div>

  <div class="page">
    <div class="header">
      <div>
        <div class="sub-agency">Republic of the Philippines &bull; Municipality of Labo, Camarines Norte</div>
        <h1>Office of the Municipal Agriculturist (OMAg)</h1>
        <div style="font-size:12px; font-weight:bold; color:#0f766e;">Rice Seed Subsidy Valuation &amp; Financial Summary Report</div>
      </div>
      <div class="meta">
        <div><strong>Generated:</strong> <?= htmlspecialchars($generatedAt) ?></div>
        <div><strong>Prepared by:</strong> <?= htmlspecialchars($generatedBy) ?></div>
        <div><strong>Coverage:</strong> 52 Barangays (2,860.19 ha)</div>
      </div>
    </div>

    <div class="kpi-grid">
      <div class="kpi">
        <div class="kpi-label">Total Disbursed Subsidy</div>
        <div class="kpi-val">&#8369;<?= number_format($grandDisbursed, 2) ?></div>
        <div class="kpi-sub"><?= number_format($totals['total_released_bags']) ?> bags issued (<?= number_format($totals['total_area_ha'], 2) ?> ha)</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Remaining Stock Value</div>
        <div class="kpi-val">&#8369;<?= number_format($grandStock, 2) ?></div>
        <div class="kpi-sub"><?= number_format($totals['total_remaining_bags']) ?> bags in warehouse</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Hybrid Valuation</div>
        <div class="kpi-val">&#8369;<?= number_format($totals['hybrid_disbursed_php'], 2) ?></div>
        <div class="kpi-sub">Stock: &#8369;<?= number_format($totals['hybrid_stock_php'], 2) ?></div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Inbred Valuation</div>
        <div class="kpi-val">&#8369;<?= number_format($totals['inbred_disbursed_php'], 2) ?></div>
        <div class="kpi-sub">Stock: &#8369;<?= number_format($totals['inbred_stock_php'], 2) ?></div>
      </div>
    </div>

    <h2>1. Seed Lot Financial &amp; Inventory Valuation</h2>
    <table>
      <thead>
        <tr>
          <th>Lot Number</th>
          <th>Variety</th>
          <th>Class</th>
          <th class="num">Unit Cost (&#8369;)</th>
          <th class="num">Bags Released</th>
          <th class="num">Disbursed Value (&#8369;)</th>
          <th class="num">Bags Left</th>
          <th class="num">Remaining Value (&#8369;)</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($batches)): ?>
          <tr><td colspan="8" style="text-align:center; color:#64748b;">No seed batch records found.</td></tr>
        <?php else: ?>
          <?php foreach ($batches as $b): ?>
            <tr>
              <td><strong><?= htmlspecialchars((string)$b['lot_number']) ?></strong></td>
              <td><?= htmlspecialchars((string)$b['variety_code']) ?></td>
              <td><?= htmlspecialchars((string)$b['seed_class']) ?></td>
              <td class="num"><?= number_format((float)$b['effective_unit_cost'], 2) ?></td>
              <td class="num"><?= number_format((int)$b['released_bags']) ?></td>
              <td class="num"><?= number_format((float)$b['disbursed_value'], 2) ?></td>
              <td class="num"><?= number_format((int)$b['bags_remaining']) ?></td>
              <td class="num"><?= number_format((float)$b['stock_value'], 2) ?></td>
            </tr>
          <?php endforeach; ?>
          <tr class="total-row">
            <td colspan="4">TOTAL SEED SUBSIDY &amp; WAREHOUSE VALUATION</td>
            <td class="num"><?= number_format($totals['total_released_bags']) ?></td>
            <td class="num">&#8369;<?= number_format($grandDisbursed, 2) ?></td>
            <td class="num"><?= number_format($totals['total_remaining_bags']) ?></td>
            <td class="num">&#8369;<?= number_format($grandStock, 2) ?></td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>

    <h2>2. Barangay Seed Distribution Summary (Top 15 Barangays)</h2>
    <table>
      <thead>
        <tr>
          <th>Barangay</th>
          <th class="num">RSBSA Farmers Served</th>
          <th class="num">Total Bags Released</th>
          <th class="num">Rice Area Covered (ha)</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($barangaySummary)): ?>
          <tr><td colspan="4" style="text-align:center; color:#64748b;">No barangay distribution records logged yet.</td></tr>
        <?php else: ?>
          <?php foreach ($barangaySummary as $br): ?>
            <tr>
              <td><?= htmlspecialchars((string)$br['barangay_name']) ?></td>
              <td class="num"><?= number_format((int)$br['farmers_served']) ?></td>
              <td class="num"><?= number_format((int)$br['bags_released']) ?></td>
              <td class="num"><?= number_format((float)$br['area_ha'], 2) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>

    <div class="signatories">
      <div>
        <div>Prepared by:</div>
        <div class="sig-line"><?= htmlspecialchars($generatedBy) ?></div>
        <div>System Administrator / Rice Program Focal, OMAg Labo</div>
      </div>
      <div>
        <div>Noted &amp; Approved by:</div>
        <div class="sig-line">Municipal Agriculturist</div>
        <div>Office of the Municipal Agriculturist, Labo, Camarines Norte</div>
      </div>
    </div>
  </div>

  <script>
    window.addEventListener('load', () => {
      setTimeout(() => window.print(), 250);
    });
  </script>
</body>
</html>