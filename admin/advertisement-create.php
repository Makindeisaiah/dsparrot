<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$admin = requireSuperAdmin($pdo);

$errors = [];
$success = '';

$advertisers = [];
$placements = [];

try {
    $advertisers = $pdo->query(
        "SELECT id, company_name, contact_name, email, phone
         FROM advertisers
         WHERE status = 'active'
         ORDER BY company_name ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $placements = $pdo->query(
        "SELECT id, placement_key, placement_name, page_location,
                description, width_px, height_px, provider, is_enabled
         FROM ad_placements
         WHERE is_enabled = 1
         ORDER BY sort_order ASC, placement_name ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('DSPARROT campaign form load error: ' . $e->getMessage());
    http_response_code(500);
    exit('The advertising database is not ready. Please import the advertising database schema and try again.');
}

$form = [
    'advertiser_mode' => 'existing',
    'advertiser_id' => '',
    'company_name' => '',
    'contact_name' => '',
    'email' => '',
    'phone' => '',
    'website_url' => '',
    'title' => '',
    'destination_url' => '',
    'alt_text' => '',
    'placement_id' => '',
    'starts_at' => '',
    'ends_at' => '',
    'price_amount' => '',
    'currency' => 'NGN',
    'initial_payment' => '0',
    'payment_method' => '',
    'payment_reference' => '',
    'payment_date' => date('Y-m-d\TH:i'),
    'status' => 'pending',
    'notes' => '',
];

function campaignDateToSql(string $value): ?string
{
    $date = DateTime::createFromFormat('Y-m-d\TH:i', $value);
    $validation = DateTime::getLastErrors();

    if (!$date || ($validation !== false && ($validation['warning_count'] > 0 || $validation['error_count'] > 0))) {
        return null;
    }

    return $date->format('Y-m-d H:i:s');
}

function campaignMoney($value): ?float
{
    if (!is_string($value) && !is_numeric($value)) {
        return null;
    }

    $value = trim((string) $value);
    if ($value === '' || !preg_match('/^\d{1,10}(\.\d{1,2})?$/', $value)) {
        return null;
    }

    return (float) $value;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($form as $key => $default) {
        if ($key === 'notes') {
            $form[$key] = trim((string) ($_POST[$key] ?? ''));
        } else {
            $form[$key] = trim((string) ($_POST[$key] ?? $default));
        }
    }

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session security token has expired. Refresh the page and try again.';
    }

    $advertiserMode = in_array($form['advertiser_mode'], ['existing', 'new'], true)
        ? $form['advertiser_mode']
        : 'existing';

    $advertiserId = null;
    if ($advertiserMode === 'existing') {
        if (!ctype_digit($form['advertiser_id']) || (int) $form['advertiser_id'] < 1) {
            $errors[] = 'Please select an advertiser.';
        } else {
            $advertiserId = (int) $form['advertiser_id'];
        }
    } else {
        if ($form['company_name'] === '' || mb_strlen($form['company_name']) > 190) {
            $errors[] = 'Enter a company name (maximum 190 characters).';
        }
        if ($form['contact_name'] !== '' && mb_strlen($form['contact_name']) > 150) {
            $errors[] = 'The contact name is too long.';
        }
        if ($form['email'] !== '' && (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($form['email']) > 190)) {
            $errors[] = 'Enter a valid advertiser email address.';
        }
        if ($form['phone'] !== '' && mb_strlen($form['phone']) > 50) {
            $errors[] = 'The phone number is too long.';
        }
        if ($form['website_url'] !== '' && (!filter_var($form['website_url'], FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i', $form['website_url']) || mb_strlen($form['website_url']) > 500)) {
            $errors[] = 'Enter a valid advertiser website URL beginning with http:// or https://.';
        }
    }

    if ($form['title'] === '' || mb_strlen($form['title']) > 190) {
        $errors[] = 'Enter an advertisement title (maximum 190 characters).';
    }

    if (!filter_var($form['destination_url'], FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i', $form['destination_url']) || mb_strlen($form['destination_url']) > 1000) {
        $errors[] = 'Enter a valid destination URL beginning with http:// or https://.';
    }

    if ($form['alt_text'] !== '' && mb_strlen($form['alt_text']) > 255) {
        $errors[] = 'Alternative text must not exceed 255 characters.';
    }

    if (!ctype_digit($form['placement_id']) || (int) $form['placement_id'] < 1) {
        $errors[] = 'Select an advertising placement.';
    }

    $startSql = campaignDateToSql($form['starts_at']);
    $endSql = campaignDateToSql($form['ends_at']);

    if ($startSql === null) {
        $errors[] = 'Enter a valid campaign start date and time.';
    }
    if ($endSql === null) {
        $errors[] = 'Enter a valid campaign end date and time.';
    }
    if ($startSql !== null && $endSql !== null && strtotime($endSql) <= strtotime($startSql)) {
        $errors[] = 'The campaign end date must be later than the start date.';
    }

    $priceAmount = campaignMoney($form['price_amount']);
    $initialPayment = campaignMoney($form['initial_payment']);

    if ($priceAmount === null) {
        $errors[] = 'Enter a valid campaign price. Use numbers with up to two decimal places.';
    }
    if ($initialPayment === null) {
        $errors[] = 'Enter a valid initial payment amount.';
    }
    if ($priceAmount !== null && $initialPayment !== null && $initialPayment > $priceAmount) {
        $errors[] = 'The initial payment cannot be greater than the campaign price.';
    }

    $allowedCurrencies = ['NGN', 'USD', 'EUR', 'GBP', 'XOF'];
    if (!in_array($form['currency'], $allowedCurrencies, true)) {
        $errors[] = 'Select a supported campaign currency.';
    }

    $allowedStatuses = ['draft', 'pending', 'active'];
    if (!in_array($form['status'], $allowedStatuses, true)) {
        $errors[] = 'Select a valid initial campaign status.';
    }

    if ($initialPayment !== null && $priceAmount !== null && $form['status'] === 'active' && $initialPayment < $priceAmount) {
        $errors[] = 'A campaign can only be activated when its full price has been paid.';
    }

    $paymentDateSql = null;
    if ($initialPayment !== null && $initialPayment > 0) {
        $paymentDateSql = campaignDateToSql($form['payment_date']);
        if ($paymentDateSql === null) {
            $errors[] = 'Enter a valid payment date.';
        }
        if ($form['payment_method'] === '' || mb_strlen($form['payment_method']) > 100) {
            $errors[] = 'Enter the payment method for the initial payment.';
        }
        if ($form['payment_reference'] !== '' && mb_strlen($form['payment_reference']) > 190) {
            $errors[] = 'The payment reference is too long.';
        }
    }

    // Validate the selected placement and ensure it is not assigned to AdSense.
    $selectedPlacement = null;
    if (ctype_digit($form['placement_id']) && (int) $form['placement_id'] > 0) {
        foreach ($placements as $placement) {
            if ((int) $placement['id'] === (int) $form['placement_id']) {
                $selectedPlacement = $placement;
                break;
            }
        }

        if (!$selectedPlacement) {
            $errors[] = 'The selected placement is unavailable or disabled.';
        } elseif ($selectedPlacement['provider'] === 'adsense') {
            $errors[] = 'This placement is currently assigned to Google AdSense. Change its provider to Direct Ads before assigning a company campaign.';
        }
    }

    // Require a real image upload and validate its actual file type.
    $uploadedImagePath = null;
    $image = $_FILES['advertisement_image'] ?? null;
    if (!$image || !isset($image['error']) || $image['error'] === UPLOAD_ERR_NO_FILE) {
        $errors[] = 'Upload the advertisement banner image.';
    } elseif ($image['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'The image upload failed. Please try again.';
    } elseif (($image['size'] ?? 0) > 5 * 1024 * 1024) {
        $errors[] = 'The banner image must be 5 MB or smaller.';
    } elseif (!is_uploaded_file($image['tmp_name'] ?? '')) {
        $errors[] = 'The uploaded image could not be verified.';
    } else {
        $imageInfo = @getimagesize($image['tmp_name']);
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($image['tmp_name']);
        $allowedImageTypes = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
        ];

        if (!$imageInfo || !isset($allowedImageTypes[$mimeType])) {
            $errors[] = 'Upload a valid JPG, PNG, GIF or WEBP image.';
        } elseif (($imageInfo[0] ?? 0) > 8000 || ($imageInfo[1] ?? 0) > 8000) {
            $errors[] = 'The banner image dimensions are too large.';
        }
    }

    if (!$errors) {
        $uploadDirectory = dirname(__DIR__) . '/uploads/advertisements';

        if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
            $errors[] = 'The advertisement upload folder could not be created. Check folder permissions.';
        } elseif (!is_writable($uploadDirectory)) {
            $errors[] = 'The advertisement upload folder is not writable. Check folder permissions.';
        } else {
            $extension = $allowedImageTypes[$mimeType];
            $newFileName = 'ad_' . bin2hex(random_bytes(16)) . '.' . $extension;
            $destination = $uploadDirectory . '/' . $newFileName;

            if (!move_uploaded_file($image['tmp_name'], $destination)) {
                $errors[] = 'The banner image could not be saved.';
            } else {
                $uploadedImagePath = 'uploads/advertisements/' . $newFileName;
            }
        }
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            if ($advertiserMode === 'new') {
                $advertiserInsert = $pdo->prepare(
                    "INSERT INTO advertisers
                        (company_name, contact_name, email, phone, website_url, notes, status)
                     VALUES
                        (:company_name, :contact_name, :email, :phone, :website_url, :notes, 'active')"
                );
                $advertiserInsert->execute([
                    ':company_name' => $form['company_name'],
                    ':contact_name' => $form['contact_name'] !== '' ? $form['contact_name'] : null,
                    ':email' => $form['email'] !== '' ? $form['email'] : null,
                    ':phone' => $form['phone'] !== '' ? $form['phone'] : null,
                    ':website_url' => $form['website_url'] !== '' ? $form['website_url'] : null,
                    ':notes' => $form['notes'] !== '' ? $form['notes'] : null,
                ]);
                $advertiserId = (int) $pdo->lastInsertId();
            } else {
                $advertiserCheck = $pdo->prepare(
                    "SELECT id FROM advertisers WHERE id = :id AND status = 'active' LIMIT 1"
                );
                $advertiserCheck->execute([':id' => $advertiserId]);
                if (!$advertiserCheck->fetchColumn()) {
                    throw new RuntimeException('The selected advertiser is no longer active. Refresh the page and try again.');
                }
            }

            // Direct campaigns own their placement. Do not override an AdSense placement.
            $placementCheck = $pdo->prepare(
                "SELECT provider, is_enabled FROM ad_placements WHERE id = :id FOR UPDATE"
            );
            $placementCheck->execute([':id' => (int) $form['placement_id']]);
            $lockedPlacement = $placementCheck->fetch(PDO::FETCH_ASSOC);

            if (!$lockedPlacement || (int) $lockedPlacement['is_enabled'] !== 1) {
                throw new RuntimeException('The selected placement is no longer available.');
            }
            if ($lockedPlacement['provider'] === 'adsense') {
                throw new RuntimeException('This placement is assigned to Google AdSense. Choose a Direct Ads placement.');
            }

            $paymentStatus = 'unpaid';
            if ($initialPayment > 0) {
                $paymentStatus = ($initialPayment >= $priceAmount) ? 'paid' : 'partial';
            }

            $campaignInsert = $pdo->prepare(
                "INSERT INTO advertisements
                    (advertiser_id, placement_id, title, image_path, destination_url,
                     alt_text, starts_at, ends_at, price_amount, currency,
                     payment_status, status, created_by)
                 VALUES
                    (:advertiser_id, :placement_id, :title, :image_path, :destination_url,
                     :alt_text, :starts_at, :ends_at, :price_amount, :currency,
                     :payment_status, :status, :created_by)"
            );
            $campaignInsert->execute([
                ':advertiser_id' => $advertiserId,
                ':placement_id' => (int) $form['placement_id'],
                ':title' => $form['title'],
                ':image_path' => $uploadedImagePath,
                ':destination_url' => $form['destination_url'],
                ':alt_text' => $form['alt_text'] !== '' ? $form['alt_text'] : null,
                ':starts_at' => $startSql,
                ':ends_at' => $endSql,
                ':price_amount' => number_format($priceAmount, 2, '.', ''),
                ':currency' => $form['currency'],
                ':payment_status' => $paymentStatus,
                ':status' => $form['status'],
                ':created_by' => (int) $admin['id'],
            ]);

            $advertisementId = (int) $pdo->lastInsertId();

            if ($initialPayment > 0) {
                $paymentInsert = $pdo->prepare(
                    "INSERT INTO ad_payments
                        (advertisement_id, amount, currency, payment_method, reference,
                         payment_date, notes, recorded_by)
                     VALUES
                        (:advertisement_id, :amount, :currency, :payment_method, :reference,
                         :payment_date, :notes, :recorded_by)"
                );
                $paymentInsert->execute([
                    ':advertisement_id' => $advertisementId,
                    ':amount' => number_format($initialPayment, 2, '.', ''),
                    ':currency' => $form['currency'],
                    ':payment_method' => $form['payment_method'],
                    ':reference' => $form['payment_reference'] !== '' ? $form['payment_reference'] : null,
                    ':payment_date' => $paymentDateSql,
                    ':notes' => 'Initial payment recorded during campaign creation.',
                    ':recorded_by' => (int) $admin['id'],
                ]);
            }

            if ($lockedPlacement['provider'] === 'none') {
                $providerUpdate = $pdo->prepare(
                    "UPDATE ad_placements SET provider = 'direct' WHERE id = :id"
                );
                $providerUpdate->execute([':id' => (int) $form['placement_id']]);
            }

            $pdo->commit();

            header('Location: advertisements.php?created=1');
            exit;

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($uploadedImagePath !== null) {
                $savedImage = dirname(__DIR__) . '/' . $uploadedImagePath;
                if (is_file($savedImage)) {
                    @unlink($savedImage);
                }
            }

            error_log('DSPARROT campaign creation error: ' . $e->getMessage());
            $errors[] = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'The campaign could not be created. Please check the information and try again.';
        }
    } elseif ($uploadedImagePath !== null) {
        $savedImage = dirname(__DIR__) . '/' . $uploadedImagePath;
        if (is_file($savedImage)) {
            @unlink($savedImage);
        }
    }
}

function placementDimensions(array $placement): string
{
    if (!empty($placement['width_px']) && !empty($placement['height_px'])) {
        return (int) $placement['width_px'] . ' × ' . (int) $placement['height_px'] . ' px';
    }

    return 'Flexible size';
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Campaign | DSPARROT Admin</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, sans-serif; background: #f4f6fa; color: #1f2937; }
        .main { margin-left: 250px; padding: 30px; min-height: 100vh; }
        .topbar { display: flex; justify-content: space-between; align-items: center; gap: 15px; margin-bottom: 25px; }
        .topbar h1 { margin: 0; color: #172033; font-size: 25px; }
        .welcome { margin-top: 8px; color: #64748b; font-size: 14px; }
        .btn { display: inline-flex; align-items: center; justify-content: center; min-height: 40px; padding: 10px 15px; border: 1px solid #dbe2ea; border-radius: 7px; background: #fff; color: #26364f; text-decoration: none; font-size: 13px; font-weight: 600; cursor: pointer; }
        .btn-primary { background: #263b60; border-color: #263b60; color: #fff; }
        .btn:hover { opacity: .9; }
        .form-layout { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: 22px; align-items: start; }
        .form-main, .side-card { background: #fff; border: 1px solid #edf0f5; border-radius: 10px; }
        .form-main { padding: 25px; }
        .side-card { padding: 21px; margin-bottom: 18px; }
        .section-title { margin: 0 0 20px; padding-bottom: 14px; border-bottom: 1px solid #edf0f5; color: #172033; font-size: 17px; }
        .form-section + .form-section { margin-top: 29px; }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 17px; }
        .field { min-width: 0; }
        .field.full { grid-column: 1 / -1; }
        label { display: block; margin-bottom: 8px; color: #334155; font-size: 12px; font-weight: 700; }
        .required { color: #dc2626; }
        input, select, textarea { width: 100%; min-height: 43px; padding: 11px 12px; border: 1px solid #dbe2ea; border-radius: 7px; background: #fff; color: #172033; font: inherit; font-size: 13px; outline: none; }
        textarea { min-height: 95px; resize: vertical; }
        input:focus, select:focus, textarea:focus { border-color: #526d9b; box-shadow: 0 0 0 3px rgba(38, 59, 96, .08); }
        .help { margin-top: 6px; color: #94a3b8; font-size: 11px; line-height: 1.5; }
        .segmented { display: flex; gap: 8px; margin-bottom: 17px; }
        .segmented label { display: inline-flex; align-items: center; gap: 7px; margin: 0; padding: 10px 12px; border: 1px solid #dbe2ea; border-radius: 7px; font-weight: 600; cursor: pointer; }
        .segmented input { width: auto; min-height: auto; margin: 0; }
        .conditional { display: none; }
        .conditional.visible { display: block; }
        .payment-fields { margin-top: 17px; padding: 17px; border: 1px solid #e7edf4; border-radius: 8px; background: #f8fafc; }
        .notice { padding: 14px 16px; margin-bottom: 20px; border-radius: 8px; font-size: 13px; line-height: 1.6; }
        .notice-error { border: 1px solid #fecaca; background: #fef2f2; color: #991b1b; }
        .notice-info { border: 1px solid #dbeafe; background: #eff6ff; color: #1e40af; }
        .error-list { margin: 8px 0 0; padding-left: 19px; }
        .form-actions { display: flex; justify-content: flex-end; flex-wrap: wrap; gap: 10px; margin-top: 28px; padding-top: 20px; border-top: 1px solid #edf0f5; }
        .side-card h3 { margin: 0 0 12px; color: #172033; font-size: 15px; }
        .side-card p, .side-card li { color: #64748b; font-size: 12px; line-height: 1.7; }
        .side-card ul { margin: 10px 0 0; padding-left: 18px; }
        .placement-meta { display: block; margin-top: 5px; color: #94a3b8; font-size: 11px; }
        .image-preview { display: none; width: 100%; max-height: 180px; margin-top: 12px; object-fit: contain; border: 1px solid #edf0f5; border-radius: 7px; background: #f8fafc; }
        .image-preview.visible { display: block; }
        @media(max-width: 1100px) { .form-layout { grid-template-columns: minmax(0, 1fr); } .side-column { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 15px; } }
        @media(max-width: 700px) { .main { margin-left: 0; padding: 20px 14px; } .topbar { align-items: flex-start; flex-direction: column; } .topbar h1 { font-size: 21px; } .form-main { padding: 18px; } .form-grid { grid-template-columns: minmax(0, 1fr); } .field.full { grid-column: auto; } .side-column { grid-template-columns: minmax(0, 1fr); } .form-actions { justify-content: stretch; } .form-actions .btn { flex: 1; } }
    </style>
</head>
<body>

<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>

<main class="main">
    <div class="topbar">
        <div>
            <h1>Create Advertising Campaign</h1>
            <div class="welcome">Add a company advertisement to one of DSPARROT's website placements.</div>
        </div>
        <a class="btn" href="advertisements.php">← Back to Advertisements</a>
    </div>

    <?php if ($errors): ?>
        <div class="notice notice-error" role="alert">
            <strong>Please review the following:</strong>
            <ul class="error-list">
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (empty($placements)): ?>
        <div class="notice notice-info">
            No enabled advertising placements are available. Enable a placement in Advertisement Settings before creating a campaign.
        </div>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data" class="form-layout">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">

        <div class="form-main">
            <section class="form-section">
                <h2 class="section-title">Advertiser Information</h2>
                <div class="segmented">
                    <label><input type="radio" name="advertiser_mode" value="existing" <?= $form['advertiser_mode'] !== 'new' ? 'checked' : '' ?> onchange="toggleAdvertiserMode()"> Existing advertiser</label>
                    <label><input type="radio" name="advertiser_mode" value="new" <?= $form['advertiser_mode'] === 'new' ? 'checked' : '' ?> onchange="toggleAdvertiserMode()"> New advertiser</label>
                </div>

                <div id="existingAdvertiser" class="conditional <?= $form['advertiser_mode'] !== 'new' ? 'visible' : '' ?>">
                    <div class="field">
                        <label for="advertiser_id">Select company <span class="required">*</span></label>
                        <select name="advertiser_id" id="advertiser_id">
                            <option value="">Choose an advertiser</option>
                            <?php foreach ($advertisers as $advertiser): ?>
                                <option value="<?= (int) $advertiser['id'] ?>" <?= (string) $form['advertiser_id'] === (string) $advertiser['id'] ? 'selected' : '' ?>><?= e($advertiser['company_name']) ?><?= !empty($advertiser['contact_name']) ? ' — ' . e($advertiser['contact_name']) : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (!$advertisers): ?><div class="help">There are no active advertiser profiles yet. Select “New advertiser” to add the first company.</div><?php endif; ?>
                    </div>
                </div>

                <div id="newAdvertiser" class="conditional <?= $form['advertiser_mode'] === 'new' ? 'visible' : '' ?>">
                    <div class="form-grid">
                        <div class="field">
                            <label for="company_name">Company name <span class="required">*</span></label>
                            <input type="text" id="company_name" name="company_name" maxlength="190" value="<?= e($form['company_name']) ?>" placeholder="e.g. Acme Ltd">
                        </div>
                        <div class="field">
                            <label for="contact_name">Contact person</label>
                            <input type="text" id="contact_name" name="contact_name" maxlength="150" value="<?= e($form['contact_name']) ?>" placeholder="Contact person's name">
                        </div>
                        <div class="field">
                            <label for="email">Email address</label>
                            <input type="email" id="email" name="email" maxlength="190" value="<?= e($form['email']) ?>" placeholder="company@example.com">
                        </div>
                        <div class="field">
                            <label for="phone">Phone number</label>
                            <input type="text" id="phone" name="phone" maxlength="50" value="<?= e($form['phone']) ?>" placeholder="Company phone number">
                        </div>
                        <div class="field full">
                            <label for="website_url">Company website</label>
                            <input type="url" id="website_url" name="website_url" maxlength="500" value="<?= e($form['website_url']) ?>" placeholder="https://company.com">
                        </div>
                    </div>
                </div>
            </section>

            <section class="form-section">
                <h2 class="section-title">Advertisement Creative</h2>
                <div class="form-grid">
                    <div class="field full">
                        <label for="title">Campaign / advertisement title <span class="required">*</span></label>
                        <input type="text" id="title" name="title" maxlength="190" required value="<?= e($form['title']) ?>" placeholder="e.g. December Shopping Promotion">
                    </div>
                    <div class="field full">
                        <label for="destination_url">Destination URL <span class="required">*</span></label>
                        <input type="url" id="destination_url" name="destination_url" maxlength="1000" required value="<?= e($form['destination_url']) ?>" placeholder="https://advertiser-website.com/offer">
                        <div class="help">Visitors will be sent to this address when they click the advertisement.</div>
                    </div>
                    <div class="field full">
                        <label for="advertisement_image">Banner image <span class="required">*</span></label>
                        <input type="file" id="advertisement_image" name="advertisement_image" accept=".jpg,.jpeg,.png,.gif,.webp,image/jpeg,image/png,image/gif,image/webp" required>
                        <div class="help">JPG, PNG, GIF or WEBP. Maximum file size: 5 MB. Recommended dimensions depend on the selected placement.</div>
                        <img id="imagePreview" class="image-preview" alt="Advertisement image preview">
                    </div>
                    <div class="field full">
                        <label for="alt_text">Image alternative text</label>
                        <input type="text" id="alt_text" name="alt_text" maxlength="255" value="<?= e($form['alt_text']) ?>" placeholder="Describe the advertisement image">
                    </div>
                </div>
            </section>

            <section class="form-section">
                <h2 class="section-title">Placement & Campaign Schedule</h2>
                <div class="form-grid">
                    <div class="field full">
                        <label for="placement_id">Website placement <span class="required">*</span></label>
                        <select name="placement_id" id="placement_id" required>
                            <option value="">Choose an ad placement</option>
                            <?php foreach ($placements as $placement): ?>
                                <?php if ($placement['provider'] !== 'adsense'): ?>
                                    <option value="<?= (int) $placement['id'] ?>" data-width="<?= (int) ($placement['width_px'] ?? 0) ?>" data-height="<?= (int) ($placement['height_px'] ?? 0) ?>" <?= (string) $form['placement_id'] === (string) $placement['id'] ? 'selected' : '' ?>><?= e($placement['placement_name']) ?> — <?= e(ucfirst($placement['page_location'])) ?> (<?= e(placementDimensions($placement)) ?>)</option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                        <div class="help">Placements currently assigned to Google AdSense cannot be used for direct company campaigns.</div>
                    </div>
                    <div class="field">
                        <label for="starts_at">Campaign starts <span class="required">*</span></label>
                        <input type="datetime-local" id="starts_at" name="starts_at" required value="<?= e($form['starts_at']) ?>">
                    </div>
                    <div class="field">
                        <label for="ends_at">Campaign ends <span class="required">*</span></label>
                        <input type="datetime-local" id="ends_at" name="ends_at" required value="<?= e($form['ends_at']) ?>">
                    </div>
                </div>
            </section>

            <section class="form-section">
                <h2 class="section-title">Pricing & Initial Payment</h2>
                <div class="form-grid">
                    <div class="field">
                        <label for="price_amount">Campaign price <span class="required">*</span></label>
                        <input type="number" id="price_amount" name="price_amount" min="0" step="0.01" required value="<?= e($form['price_amount']) ?>" placeholder="0.00">
                    </div>
                    <div class="field">
                        <label for="currency">Currency <span class="required">*</span></label>
                        <select id="currency" name="currency" required>
                            <?php foreach (['NGN' => 'NGN — Nigerian Naira', 'USD' => 'USD — US Dollar', 'EUR' => 'EUR — Euro', 'GBP' => 'GBP — British Pound', 'XOF' => 'XOF — West African CFA Franc'] as $code => $label): ?>
                                <option value="<?= e($code) ?>" <?= $form['currency'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="initial_payment">Amount received now</label>
                        <input type="number" id="initial_payment" name="initial_payment" min="0" step="0.01" value="<?= e($form['initial_payment']) ?>" placeholder="0.00">
                        <div class="help">Leave as 0 if no payment has been received yet.</div>
                    </div>
                    <div class="field">
                        <label for="status">Initial campaign status</label>
                        <select id="status" name="status">
                            <option value="draft" <?= $form['status'] === 'draft' ? 'selected' : '' ?>>Draft</option>
                            <option value="pending" <?= $form['status'] === 'pending' ? 'selected' : '' ?>>Pending approval</option>
                            <option value="active" <?= $form['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                        </select>
                        <div class="help">Active campaigns require full payment. The campaign must also be within its scheduled dates to display.</div>
                    </div>
                </div>

                <div id="paymentDetails" class="payment-fields" style="display:none;">
                    <strong style="display:block;margin-bottom:14px;color:#172033;font-size:13px;">Initial payment details</strong>
                    <div class="form-grid">
                        <div class="field">
                            <label for="payment_method">Payment method <span class="required">*</span></label>
                            <input type="text" id="payment_method" name="payment_method" maxlength="100" value="<?= e($form['payment_method']) ?>" placeholder="Bank transfer, cash, etc.">
                        </div>
                        <div class="field">
                            <label for="payment_reference">Payment reference</label>
                            <input type="text" id="payment_reference" name="payment_reference" maxlength="190" value="<?= e($form['payment_reference']) ?>" placeholder="Transaction reference">
                        </div>
                        <div class="field full">
                            <label for="payment_date">Payment date <span class="required">*</span></label>
                            <input type="datetime-local" id="payment_date" name="payment_date" value="<?= e($form['payment_date']) ?>">
                        </div>
                    </div>
                </div>
            </section>

            <div class="form-actions">
                <a href="advertisements.php" class="btn">Cancel</a>
                <button type="submit" class="btn btn-primary" <?= empty($placements) ? 'disabled' : '' ?>>Create Campaign</button>
            </div>
        </div>

        <aside class="side-column">
            <div class="side-card">
                <h3>Campaign checklist</h3>
                <ul>
                    <li>Choose or register the advertiser.</li>
                    <li>Upload a clear banner image.</li>
                    <li>Enter the destination website.</li>
                    <li>Select the correct website placement.</li>
                    <li>Set the campaign start and end dates.</li>
                    <li>Record any payment received.</li>
                </ul>
            </div>
            <div class="side-card">
                <h3>How campaign status works</h3>
                <p><strong>Draft:</strong> Saved but not ready for publication.</p>
                <p><strong>Pending:</strong> Waiting for approval or payment.</p>
                <p><strong>Active:</strong> Fully paid and eligible to run during its scheduled period.</p>
                <p>Campaigns will stop being eligible after their end date.</p>
            </div>
            <div class="side-card">
                <h3>Image upload</h3>
                <p>Accepted formats: JPG, PNG, GIF and WEBP.</p>
                <p>Maximum size: 5 MB.</p>
                <p>Images are saved in <strong>uploads/advertisements/</strong> using a generated filename.</p>
            </div>
        </aside>
    </form>
</main>

<script>
function toggleAdvertiserMode() {
    const selected = document.querySelector('input[name="advertiser_mode"]:checked')?.value || 'existing';
    document.getElementById('existingAdvertiser').classList.toggle('visible', selected === 'existing');
    document.getElementById('newAdvertiser').classList.toggle('visible', selected === 'new');
}

function togglePaymentDetails() {
    const amount = parseFloat(document.getElementById('initial_payment').value || '0');
    const panel = document.getElementById('paymentDetails');
    panel.style.display = amount > 0 ? 'block' : 'none';
}

document.getElementById('initial_payment').addEventListener('input', togglePaymentDetails);
togglePaymentDetails();

const imageInput = document.getElementById('advertisement_image');
const imagePreview = document.getElementById('imagePreview');
let previewUrl = null;
imageInput.addEventListener('change', function () {
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    const file = this.files && this.files[0];
    if (!file) {
        imagePreview.removeAttribute('src');
        imagePreview.classList.remove('visible');
        return;
    }
    previewUrl = URL.createObjectURL(file);
    imagePreview.src = previewUrl;
    imagePreview.classList.add('visible');
});
</script>

</body>
</html>
