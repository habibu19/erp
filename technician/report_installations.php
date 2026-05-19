<?php
require_once "../includes/auth.php";
requireRole(['technician']);
require_once "../config/db.php";

$pageTitle = "Ripoti ya Mauzo ya Instalations";

$technicianId = $_SESSION['user_id'];

$fromDate = trim($_GET['from_date'] ?? '');
$toDate   = trim($_GET['to_date'] ?? '');
$targetPcs = isset($_GET['goal_pcs']) ? (int)$_GET['goal_pcs'] : 0;

$hasFilters = ($fromDate !== '' && $toDate !== '' && $targetPcs > 0);
$error = '';

if ($hasFilters) {
    if (!strtotime($fromDate) || !strtotime($toDate)) {
        $error = "Tafadhali weka tarehe sahihi.";
        $hasFilters = false;
    } elseif ($fromDate > $toDate) {
        $error = "From Date haiwezi kuwa kubwa kuliko To Date.";
        $hasFilters = false;
    }
}

$reportLabel = '';
if ($hasFilters) {
    $reportLabel = date('d M Y', strtotime($fromDate)) . ' - ' . date('d M Y', strtotime($toDate));
}

$totalInstallations = 0;
$totalPcsInstalled = 0;
$goalPercent = 0;
$installationRows = [];
$salesByPerson = [];

if ($hasFilters) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                COUNT(DISTINCT i.id) AS total_installations,
                COUNT(ii.id) AS total_pcs_installed
            FROM invoices i
            LEFT JOIN invoice_items ii ON ii.invoice_id = i.id
            WHERE i.technician_id = ?
              AND DATE(i.invoice_date) BETWEEN ? AND ?
        ");
        $stmt->execute([$technicianId, $fromDate, $toDate]);
        $summary = $stmt->fetch(PDO::FETCH_ASSOC);

        $totalInstallations = (int)($summary['total_installations'] ?? 0);
        $totalPcsInstalled  = (int)($summary['total_pcs_installed'] ?? 0);
    } catch (Exception $e) {
        $totalInstallations = 0;
        $totalPcsInstalled = 0;
    }

    $goalPercent = $targetPcs > 0 ? round(($totalPcsInstalled / $targetPcs) * 100) : 0;
    if ($goalPercent > 100) {
        $goalPercent = 100;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT
                COALESCE(c.customer_name, i.invoice_no) AS installation_name,
                COUNT(ii.id) AS pcs_installed,
                COUNT(CASE WHEN i.sales_person_id = ? THEN 1 END) AS my_sales,
                COUNT(CASE WHEN i.sales_person_id IS NOT NULL AND i.sales_person_id <> ? THEN 1 END) AS others_sales,
                COUNT(ii.id) AS total_sales
            FROM invoices i
            LEFT JOIN customers c ON i.customer_id = c.id
            LEFT JOIN invoice_items ii ON ii.invoice_id = i.id
            WHERE i.technician_id = ?
              AND DATE(i.invoice_date) BETWEEN ? AND ?
            GROUP BY i.id, c.customer_name, i.invoice_no
            ORDER BY i.invoice_date DESC, i.id DESC
        ");
        $stmt->execute([$technicianId, $technicianId, $technicianId, $fromDate, $toDate]);
        $installationRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $installationRows = [];
    }

    try {
        $stmt = $pdo->prepare("
            SELECT
                COALESCE(u.full_name, 'Hakuna') AS person_name,
                COUNT(ii.id) AS sales_count
            FROM invoices i
            LEFT JOIN invoice_items ii ON ii.invoice_id = i.id
            LEFT JOIN users u ON i.sales_person_id = u.id
            WHERE i.technician_id = ?
              AND DATE(i.invoice_date) BETWEEN ? AND ?
            GROUP BY i.sales_person_id, u.full_name
            ORDER BY sales_count DESC
        ");
        $stmt->execute([$technicianId, $fromDate, $toDate]);
        $salesByPerson = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $salesByPerson = [];
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<style>
.report-wrapper {
    background: #f2f2f2;
    padding: 15px;
}
.report-sheet {
    background: #ffffff;
    border: 1px solid #cfcfcf;
    box-shadow: 0 2px 10px rgba(0,0,0,.08);
}
.top-strip {
    height: 22px;
    background: linear-gradient(90deg, #1e3e73, #355b97, #1e3e73);
}
.report-heading {
    text-align: center;
    padding: 18px 15px 10px;
}
.report-heading h1 {
    margin: 0;
    font-size: 32px;
    font-weight: 800;
    color: #000;
    text-transform: uppercase;
}
.report-heading .sub1 {
    margin-top: 4px;
    font-size: 18px;
    font-weight: 500;
    color: #111;
}
.report-heading .sub2 {
    margin-top: 2px;
    font-size: 22px;
    font-weight: 700;
    color: #111;
}
.summary-row {
    margin: 0 15px 15px;
}
.summary-left {
    background: linear-gradient(90deg, #2d5db4, #3e79e0, #2d5db4);
    color: #fff;
    padding: 14px 16px;
    min-height: 92px;
}
.summary-left .title {
    font-size: 28px;
    font-weight: 700;
    margin-bottom: 6px;
}
.summary-left .stats-line {
    font-size: 17px;
    font-weight: 700;
    line-height: 1.8;
}
.summary-left .stats-line span {
    margin-right: 10px;
}
.summary-right {
    text-align: center;
    padding-top: 4px;
    min-height: 92px;
}
.gauge {
    width: 260px;
    height: 145px;
    margin: 0 auto;
    position: relative;
    overflow: hidden;
}
.gauge-bg {
    width: 260px;
    height: 260px;
    border-radius: 50%;
    background: conic-gradient(#76be43 0deg, #76be43 calc(1.8deg * <?php echo (float)$goalPercent; ?>), #d9d9d9 calc(1.8deg * <?php echo (float)$goalPercent; ?>), #d9d9d9 180deg, transparent 180deg);
    position: absolute;
    top: 0;
    left: 0;
}
.gauge-hole {
    width: 180px;
    height: 180px;
    background: #fff;
    border-radius: 50%;
    position: absolute;
    top: 40px;
    left: 40px;
}
.gauge-text {
    position: absolute;
    top: 55px;
    width: 100%;
    text-align: center;
}
.gauge-text .percent {
    font-size: 54px;
    font-weight: 800;
    color: #000;
    line-height: 1;
}
.gauge-text .label {
    font-size: 17px;
    color: #111;
    font-weight: 500;
}
.box-section {
    margin: 0 15px 15px;
    border: 1px dashed #bfbfbf;
    border-radius: 6px;
    background: #fff;
    padding: 10px;
}
.box-title {
    font-size: 21px;
    font-weight: 800;
    color: #111;
    margin: 0 0 10px;
}
.report-table {
    width: 100%;
    border-collapse: collapse;
}
.report-table th,
.report-table td {
    border: 1px solid #d7d7d7;
    padding: 8px 10px;
    font-size: 14px;
}
.report-table th {
    background: #f8f8f8;
    text-align: center;
    font-weight: 800;
}
.report-table td {
    background: #fff;
}
.center {
    text-align: center;
}
.red {
    color: #d10000;
    font-weight: 800;
}
.green-title {
    text-align: center;
    color: #4c8c1e;
    font-size: 28px;
    font-weight: 800;
    margin-top: 8px;
    margin-bottom: -5px;
}
.graph-area {
    margin: 0 15px 0;
    border: 1px dashed #bfbfbf;
    border-radius: 6px;
    background: #fff;
    padding: 10px;
}
.bottom-strip {
    margin-top: 8px;
    background: #1e3459;
    color: #fff;
    padding: 8px 14px;
    font-size: 13px;
}
.filter-box {
    background: #fff;
    border: 1px solid #d8d8d8;
    margin-bottom: 15px;
    padding: 15px;
}
.empty-state {
    background: #fff;
    border: 1px dashed #c7c7c7;
    padding: 30px;
    text-align: center;
    font-size: 18px;
    font-weight: 600;
    color: #666;
}
@media (max-width: 991px) {
    .report-heading h1 {
        font-size: 24px;
    }
    .summary-left .stats-line {
        font-size: 14px;
    }
    .gauge {
        width: 220px;
        height: 120px;
    }
    .gauge-bg {
        width: 220px;
        height: 220px;
    }
    .gauge-hole {
        width: 150px;
        height: 150px;
        top: 35px;
        left: 35px;
    }
    .gauge-text .percent {
        font-size: 42px;
    }
}
</style>

<div class="content-wrapper report-wrapper">
    <section class="content-header">
        <h1>Ripoti ya Technician</h1>
    </section>

    <section class="content">
        <div class="filter-box">
            <form method="get" class="row">
                <div class="col-md-3">
                    <label>From Date</label>
                    <input type="date" name="from_date" class="form-control" value="<?php echo htmlspecialchars($fromDate); ?>" required>
                </div>
                <div class="col-md-3">
                    <label>To Date</label>
                    <input type="date" name="to_date" class="form-control" value="<?php echo htmlspecialchars($toDate); ?>" required>
                </div>
                <div class="col-md-3">
                    <label>Goal PCs</label>
                    <input type="number" name="goal_pcs" class="form-control" min="1" value="<?php echo $targetPcs > 0 ? (int)$targetPcs : ''; ?>" placeholder="Weka target ya PCs" required>
                </div>
                <div class="col-md-3">
                    <label>&nbsp;</label><br>
                    <button type="submit" class="btn btn-primary">
                        <i class="fa fa-bar-chart"></i> Generate Report
                    </button>
                </div>
            </form>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <?php if (!$hasFilters): ?>
            <div class="empty-state">
                Tafadhali chagua From Date, To Date na Goal PCs kisha bofya Generate Report.
            </div>
        <?php else: ?>
        <div class="report-sheet">
            <div class="top-strip"></div>

            <div class="report-heading">
                <h1>RIPOTI YA MAUZO YA INSTALATIONS</h1>
                <div class="sub1">Vifaa Nilivyofunga, Sales Zangu na za Wengine</div>
                <div class="sub2"><?php echo htmlspecialchars($reportLabel); ?></div>
            </div>

            <div class="row summary-row">
                <div class="col-md-8">
                    <div class="summary-left">
                        <div class="title">Muhtasari</div>
                        <div class="stats-line">
                            <span>Total Instalations: <?php echo number_format($totalInstallations); ?></span> |
                            <span>Total PCs Nilizofunga: <?php echo number_format($totalPcsInstalled); ?></span> |
                            <span>Target PCs: <?php echo number_format($targetPcs); ?></span> |
                            <span>% Goal: <?php echo number_format($goalPercent); ?>%</span>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="summary-right">
                        <div class="gauge">
                            <div class="gauge-bg"></div>
                            <div class="gauge-hole"></div>
                            <div class="gauge-text">
                                <div class="percent"><?php echo number_format($goalPercent); ?>%</div>
                                <div class="label">Goal Achieved</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row" style="margin:0 15px;">
                <div class="col-md-8" style="padding-left:0;">
                    <div class="box-section">
                        <h3 class="box-title">Vifaa Nilivyofunga na Sales kwenye Instalations Zangu</h3>
                        <div class="table-responsive">
                            <table class="report-table">
                                <thead>
                                    <tr>
                                        <th>Instalation</th>
                                        <th>Vifaa Nilivyofunga (PCs)</th>
                                        <th>Sales Zangu</th>
                                        <th>Sales za Wengine</th>
                                        <th>Jumla Sales</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!empty($installationRows)): ?>
                                        <?php foreach ($installationRows as $row): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($row['installation_name'] ?? '-'); ?></td>
                                                <td class="center"><?php echo number_format((int)$row['pcs_installed']); ?></td>
                                                <td class="center"><?php echo number_format((int)$row['my_sales']); ?></td>
                                                <td class="center"><?php echo number_format((int)$row['others_sales']); ?></td>
                                                <td class="center red"><?php echo number_format((int)$row['total_sales']); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="5" class="center">Hakuna data kwenye tarehe ulizochagua</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="col-md-4" style="padding-right:0;">
                    <div class="box-section">
                        <h3 class="box-title">Idadi ya Sales ya Kila Mtu kwenye Instalations Zangu</h3>
                        <div class="table-responsive">
                            <table class="report-table">
                                <thead>
                                    <tr>
                                        <th>Mtu</th>
                                        <th>Idadi ya Sales</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $grandSales = 0;
                                    if (!empty($salesByPerson)):
                                        foreach ($salesByPerson as $row):
                                            $grandSales += (int)$row['sales_count'];
                                    ?>
                                        <tr>
                                            <td class="center"><?php echo htmlspecialchars($row['person_name']); ?></td>
                                            <td class="center"><?php echo number_format((int)$row['sales_count']); ?></td>
                                        </tr>
                                    <?php
                                        endforeach;
                                    ?>
                                        <tr>
                                            <th class="center">Total</th>
                                            <th class="center"><?php echo number_format($grandSales); ?></th>
                                        </tr>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="2" class="center">Hakuna data</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <div class="graph-area">
                <h3 class="box-title">Graph: Target vs Actual PCs Nilitarajia Kufunga</h3>
                <div class="green-title"><?php echo number_format($goalPercent); ?>% Goal Achieved</div>
                <canvas id="targetChart" height="95"></canvas>
            </div>

            <div class="bottom-strip">
                Ripoti iliyotengenezwa na mfumo • Data ya tarehe ulizochagua • Unaweza kutoa data yako halisi
            </div>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php if ($hasFilters): ?>
<script src="../bower_components/chart.js/Chart.min.js"></script>
<script>
(function () {
    var ctx = document.getElementById('targetChart').getContext('2d');

    new Chart(ctx, {
        type: 'bar',
        data: {
            labels: ['Target PCs', 'Actual PCs Nilizofunga'],
            datasets: [{
                label: 'PCs',
                data: [<?php echo (float)$targetPcs; ?>, <?php echo (float)$totalPcsInstalled; ?>],
                backgroundColor: ['#3c6fda', '#88c648'],
                borderColor: ['#2c58ad', '#699b34'],
                borderWidth: 1
            }]
        },
        options: {
            responsive: true,
            legend: {
                display: true,
                labels: {
                    boxWidth: 14,
                    fontSize: 14
                }
            },
            scales: {
                yAxes: [{
                    ticks: {
                        beginAtZero: true,
                        precision: 0
                    },
                    scaleLabel: {
                        display: true,
                        labelString: 'Target PC’s'
                    }
                }],
                xAxes: [{
                    ticks: {
                        fontSize: 14
                    }
                }]
            }
        }
    });
})();
</script>
<?php endif; ?>

<?php include "../includes/footer.php"; ?>