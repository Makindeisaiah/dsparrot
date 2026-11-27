<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

// Advertising management is restricted to Super Admin accounts.
$admin = requireSuperAdmin($pdo);

$pageError = '';
$stats = [
    'campaigns' => 0,
    'active' => 0,
    'pending' => 0,
    'expired' => 0,
    'impressions' => 0,
    'clicks' => 0,
    'revenue' => 0.00,
    'placements' => 0,
    'adsense' => 0,
];
$campaigns = [];
$placements = [];

try {
    // Campaign overview.
    $stats['campaigns'] = (int) $pdo->query(
        "SELECT COUNT(*) FROM advertisements"
    )->fetchColumn();

    $stats['active'] = (int) $pdo->query(
        "SELECT COUNT(*) FROM advertisements
         WHERE status = 'active'
           AND starts_at <= UTC_TIMESTAMP()
           AND ends_at >= UTC_TIMESTAMP()"
    )->fetchColumn();

    $stats['pending'] = (int) $pdo->query(
        "SELECT COUNT(*) FROM advertisements
         WHERE status IN ('pending', 'draft')"
    )->fetchColumn();

    $stats['expired'] = (int) $pdo->query(
        "SELECT COUNT(*) FROM advertisements
         WHERE ends_at < UTC_TIMESTAMP()
            OR status = 'completed'"
    )->fetchColumn();

    $stats['impressions'] = (int) $pdo->query(
        "SELECT COALESCE(SUM(impressions), 0) FROM advertisements"
    )->fetchColumn();

    $stats['clicks'] = (int) $pdo->query(
        "SELECT COALESCE(SUM(clicks), 0) FROM advertisements"
    )->fetchColumn();

    $stats['revenue'] = (float) $pdo->query(
        "SELECT COALESCE(SUM(amount), 0)
         FROM ad_payments"
    )->fetchColumn();

    $stats['placements'] = (int) $pdo->query(
        "SELECT COUNT(*) FROM ad_placements WHERE is_enabled = 1"
    )->fetchColumn();

    $stats['adsense'] = (int) $pdo->query(
        "SELECT COUNT(*) FROM ad_placements
         WHERE is_enabled = 1 AND provider = 'adsense'"
    )->fetchColumn();

    // Latest direct advertising campaigns.
    $campaignQuery = $pdo->query(
        "SELECT
            a.id,
            a.title,
            a.status,
            a.payment_status,
            a.starts_at,
            a.ends_at,
            a.price_amount,
            a.currency,
            a.impressions,
            a.clicks,
            advertiser.company_name,
            placement.placement_name
         FROM advertisements a
         INNER JOIN advertisers advertiser ON advertiser.id = a.advertiser_id
         INNER JOIN ad_placements placement ON placement.id = a.placement_id
         ORDER BY a.created_at DESC
         LIMIT 10"
    );
    $campaigns = $campaignQuery->fetchAll(PDO::FETCH_ASSOC);

    // Available ad positions and their selected provider.
    $placementQuery = $pdo->query(
        "SELECT
            id,
            placement_name,
            page_location,
            width_px,
            height_px,
            provider,
            is_enabled
         FROM ad_placements
         ORDER BY sort_order ASC, placement_name ASC"
    );
    $placements = $placementQuery->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log('DSPARROT advertising dashboard error: ' . $e->getMessage());
    $pageError = 'The advertising tables are not ready yet. Import the DSPARROT advertising database SQL file, then refresh this page.';
}

$ctr = $stats['impressions'] > 0
    ? ($stats['clicks'] / $stats['impressions']) * 100
    : 0;

function adStatusClass(string $status): string
{
    $allowed = ['active', 'pending', 'draft', 'paused', 'completed', 'cancelled'];
    return in_array($status, $allowed, true) ? 'status-' . $status : 'status-unknown';
}

function adPageLabel(string $page): string
{
    $labels = [
        'homepage' => 'Homepage',
        'article' => 'Article',
        'category' => 'Category',
        'search' => 'Search',
        'about' => 'About',
    ];

    return $labels[$page] ?? ucfirst($page);
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Advertisements | DSPARROT Admin</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f4f6fa;
            color: #1f2937;
        }
        .main {
            margin-left: 250px;
            padding: 30px;
            min-height: 100vh;
        }
        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 18px;
            margin-bottom: 28px;
        }
        .topbar h1 {
            margin: 0;
            color: #172033;
            font-size: 25px;
        }
        .welcome {
            margin-top: 8px;
            color: #64748b;
            font-size: 14px;
        }
        .top-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 40px;
            padding: 10px 15px;
            border-radius: 7px;
            border: 1px solid #dbe2ea;
            background: #fff;
            color: #26364f;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
        }
        .btn-primary {
            background: #263b60;
            border-color: #263b60;
            color: #fff;
        }
        .btn:hover { opacity: .9; }
        .notice {
            padding: 15px 17px;
            margin-bottom: 22px;
            border: 1px solid #f3d28a;
            border-radius: 8px;
            background: #fffbeb;
            color: #92400e;
            font-size: 13px;
            line-height: 1.6;
        }
        .stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 17px;
            margin-bottom: 25px;
        }
        .stat-card {
            min-width: 0;
            padding: 21px;
            background: #fff;
            border: 1px solid #edf0f5;
            border-radius: 10px;
        }
        .stat-card p {
            margin: 0 0 13px;
            color: #64748b;
            font-size: 13px;
        }
        .stat-card h2 {
            margin: 0;
            color: #172033;
            font-size: 27px;
            overflow-wrap: anywhere;
        }
        .stat-note {
            margin-top: 8px;
            color: #94a3b8;
            font-size: 11px;
        }
        .section {
            margin-bottom: 23px;
            padding: 23px;
            background: #fff;
            border: 1px solid #edf0f5;
            border-radius: 10px;
            overflow: hidden;
        }
        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 19px;
        }
        .section-heading h2 {
            margin: 0;
            color: #172033;
            font-size: 18px;
        }
        .section-heading p {
            margin: 6px 0 0;
            color: #94a3b8;
            font-size: 12px;
        }
        .table-wrap { width: 100%; overflow-x: auto; }
        table {
            width: 100%;
            min-width: 850px;
            border-collapse: collapse;
        }
        th, td {
            padding: 14px 12px;
            border-bottom: 1px solid #edf0f5;
            text-align: left;
            vertical-align: middle;
            font-size: 12px;
        }
        th {
            color: #64748b;
            font-weight: 600;
            white-space: nowrap;
        }
        td { color: #334155; }
        .campaign-title { color: #172033; font-weight: 600; }
        .muted { display: block; margin-top: 5px; color: #94a3b8; font-size: 11px; }
        .status, .provider {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            text-transform: capitalize;
            white-space: nowrap;
        }
        .status-active { background: #dcfce7; color: #166534; }
        .status-pending { background: #fef3c7; color: #92400e; }
        .status-draft { background: #f1f5f9; color: #475569; }
        .status-paused { background: #ffedd5; color: #9a3412; }
        .status-completed { background: #dbeafe; color: #1e40af; }
        .status-cancelled, .status-unknown { background: #fee2e2; color: #991b1b; }
        .provider-direct { background: #e0e7ff; color: #3730a3; }
        .provider-adsense { background: #dbeafe; color: #1e40af; }
        .provider-none { background: #f1f5f9; color: #64748b; }
        .enabled { color: #15803d; font-weight: 600; }
        .disabled { color: #b91c1c; font-weight: 600; }
        .empty {
            padding: 28px 10px;
            color: #94a3b8;
            text-align: center;
            font-size: 13px;
        }
        .quick-links {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 13px;
        }
        .quick-link {
            display: block;
            padding: 17px;
            border: 1px solid #edf0f5;
            border-radius: 8px;
            color: #263b60;
            text-decoration: none;
        }
        .quick-link strong { display: block; margin-bottom: 6px; font-size: 13px; }
        .quick-link span { color: #64748b; font-size: 11px; line-height: 1.5; }
        .quick-link:hover { border-color: #aebbd0; background: #fafcff; }
        @media (max-width: 1100px) {
            .stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 800px) {
            .quick-links { grid-template-columns: 1fr; }
        }
        @media (max-width: 650px) {
            .main { margin-left: 0; padding: 20px 14px; }
            .topbar { align-items: flex-start; flex-direction: column; }
            .topbar h1 { font-size: 21px; }
            .stats { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
            .stat-card { padding: 15px; }
            .stat-card h2 { font-size: 22px; }
            .section { padding: 17px; }
            .section-heading { align-items: flex-start; flex-direction: column; }
        }
        @media (max-width: 380px) {
            .stats { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>

<main class="main">
    <header class="topbar">
        <div>
            <h1>Advertisement Management</h1>
            <div class="welcome">Manage DSPARROT advertising campaigns, placements and performance.</div>
        </div>
        <div class="top-actions">
            <a class="btn" href="advertisement-settings.php">Ad Settings</a>
            <a class="btn btn-primary" href="advertisement-create.php">+ Create Campaign</a>
        </div>
    </header>

    <?php if ($pageError !== ''): ?>
        <div class="notice"><?= e($pageError) ?></div>
    <?php endif; ?>

    <section class="stats">
        <div class="stat-card">
            <p>Total Campaigns</p>
            <h2><?= number_format($stats['campaigns']) ?></h2>
            <div class="stat-note">All direct advertising campaigns</div>
        </div>
        <div class="stat-card">
            <p>Active Campaigns</p>
            <h2><?= number_format($stats['active']) ?></h2>
            <div class="stat-note">Currently within their scheduled dates</div>
        </div>
        <div class="stat-card">
            <p>Pending / Draft</p>
            <h2><?= number_format($stats['pending']) ?></h2>
            <div class="stat-note">Campaigns awaiting activation</div>
        </div>
        <div class="stat-card">
            <p>Expired Campaigns</p>
            <h2><?= number_format($stats['expired']) ?></h2>
            <div class="stat-note">Ended or marked completed</div>
        </div>
        <div class="stat-card">
            <p>Total Impressions</p>
            <h2><?= number_format($stats['impressions']) ?></h2>
            <div class="stat-note">Recorded direct-ad views</div>
        </div>
        <div class="stat-card">
            <p>Total Clicks</p>
            <h2><?= number_format($stats['clicks']) ?></h2>
            <div class="stat-note">Recorded direct-ad clicks</div>
        </div>
        <div class="stat-card">
            <p>Direct Ad Revenue</p>
            <h2>₦<?= number_format($stats['revenue'], 2) ?></h2>
            <div class="stat-note">Payments recorded in the system</div>
        </div>
        <div class="stat-card">
            <p>Enabled Ad Placements</p>
            <h2><?= number_format($stats['placements']) ?></h2>
            <div class="stat-note"><?= number_format($stats['adsense']) ?> configured for AdSense</div>
        </div>
    </section>

    <section class="section">
        <div class="section-heading">
            <div>
                <h2>Recent Advertising Campaigns</h2>
                <p>The latest direct advertisements added to DSPARROT.</p>
            </div>
            <a class="btn" href="advertisers.php">Manage Advertisers</a>
        </div>

        <?php if ($campaigns): ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Campaign</th>
                            <th>Advertiser</th>
                            <th>Placement</th>
                            <th>Period</th>
                            <th>Amount</th>
                            <th>Payment</th>
                            <th>Status</th>
                            <th>Performance</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($campaigns as $campaign): ?>
                        <tr>
                            <td><span class="campaign-title"><?= e($campaign['title']) ?></span><span class="muted">#<?= (int) $campaign['id'] ?></span></td>
                            <td><?= e($campaign['company_name']) ?></td>
                            <td><?= e($campaign['placement_name']) ?></td>
                            <td><?= e(date('d M Y', strtotime($campaign['starts_at']))) ?><span class="muted">to <?= e(date('d M Y', strtotime($campaign['ends_at']))) ?></span></td>
                            <td><?= e($campaign['currency']) ?> <?= number_format((float) $campaign['price_amount'], 2) ?></td>
                            <td><?= e(ucfirst($campaign['payment_status'])) ?></td>
                            <td><span class="status <?= e(adStatusClass($campaign['status'])) ?>"><?= e($campaign['status']) ?></span></td>
                            <td><?= number_format((int) $campaign['impressions']) ?> views<span class="muted"><?= number_format((int) $campaign['clicks']) ?> clicks</span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="empty">No advertising campaigns have been created yet. Use “Create Campaign” to add your first direct advertisement.</div>
        <?php endif; ?>
    </section>

    <section class="section">
        <div class="section-heading">
            <div>
                <h2>Website Ad Placements</h2>
                <p>Choose whether each website position will use a direct company ad, Google AdSense or remain disabled.</p>
            </div>
            <a class="btn" href="advertisement-settings.php">Configure Placements</a>
        </div>

        <?php if ($placements): ?>
            <div class="table-wrap">
                <table style="min-width: 650px;">
                    <thead>
                        <tr>
                            <th>Placement</th>
                            <th>Page</th>
                            <th>Dimensions</th>
                            <th>Provider</th>
                            <th>Availability</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($placements as $placement): ?>
                        <?php $provider = $placement['provider']; ?>
                        <tr>
                            <td><span class="campaign-title"><?= e($placement['placement_name']) ?></span></td>
                            <td><?= e(adPageLabel($placement['page_location'])) ?></td>
                            <td><?= $placement['width_px'] && $placement['height_px'] ? (int) $placement['width_px'] . ' × ' . (int) $placement['height_px'] . ' px' : 'Responsive' ?></td>
                            <td><span class="provider <?= e('provider-' . $provider) ?>"><?= e($provider === 'none' ? 'Not selected' : ucfirst($provider)) ?></span></td>
                            <td class="<?= (int) $placement['is_enabled'] === 1 ? 'enabled' : 'disabled' ?>"><?= (int) $placement['is_enabled'] === 1 ? 'Enabled' : 'Disabled' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="empty">No ad placements found. Import the advertising database SQL file to create the default positions.</div>
        <?php endif; ?>
    </section>

    <section class="section">
        <div class="section-heading">
            <div>
                <h2>Advertising Tools</h2>
                <p>Shortcuts for managing your advertising operations.</p>
            </div>
        </div>
        <div class="quick-links">
            <a class="quick-link" href="advertisers.php"><strong>Advertisers</strong><span>Manage company profiles and contact information.</span></a>
            <a class="quick-link" href="advertisement-analytics.php"><strong>Campaign Analytics</strong><span>Review impressions, clicks and click-through rates.</span></a>
            <a class="quick-link" href="advertisement-settings.php"><strong>Ad Settings</strong><span>Configure AdSense details and website ad positions.</span></a>
        </div>
    </section>
</main>
</body>
</html>
