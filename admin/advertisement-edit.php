<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$admin = requireSuperAdmin($pdo);

$advertisementId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$advertisementId || $advertisementId < 1) {
    http_response_code(400);
    exit('Invalid advertisement ID.');
}

$errors = [];
$advertisement = null;
$advertisers = [];
$placements = [];
$paymentHistory = [];
$totalPaid = 0.0;

function editCampaignDateToSql(string $value): ?string
{
    $date = DateTime::createFromFormat('Y-m-d\\TH:i', $value);
    $validation = DateTime::getLastErrors();
    if (!$date || ($validation !== false && ($validation['warning_count'] > 0 || $validation['error_count'] > 0))) {
        return null;
    }
    return $date->format('Y-m-d H:i:s');
}

function editCampaignDateForInput(?string $value): string
{
    if (!$value) return '';
    try {
        return (new DateTime($value))->format('Y-m-d\\TH:i');
    } catch (Throwable $e) {
        return '';
    }
}

function editCampaignMoney($value): ?float
{
    if (!is_string($value) && !is_numeric($value)) return null;
    $value = trim((string) $value);
    if ($value === '' || !preg_match('/^\\d{1,10}(\\.\\d{1,2})?$/', $value)) return null;
    return (float) $value;
}

function editPlacementDimensions(array $placement): string
{
    if (!empty($placement['width_px']) && !empty($placement['height_px'])) {
        return (int) $placement['width_px'] . ' × ' . (int) $placement['height_px'] . ' px';
    }
    return 'Flexible size';
}

try {
    $campaignQuery = $pdo->prepare(
        "SELECT a.*, advertiser.company_name, placement.placement_name
         FROM advertisements a
         INNER JOIN advertisers advertiser ON advertiser.id = a.advertiser_id
         INNER JOIN ad_placements placement ON placement.id = a.placement_id
         WHERE a.id = :id
         LIMIT 1"
    );
    $campaignQuery->execute([':id' => $advertisementId]);
    $advertisement = $campaignQuery->fetch(PDO::FETCH_ASSOC);

    if (!$advertisement) {
        http_response_code(404);
        exit('Advertisement not found.');
    }

    $advertisers = $pdo->query(
        "SELECT id, company_name, status FROM advertisers ORDER BY company_name ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $placementQuery = $pdo->prepare(
        "SELECT id, placement_name, page_location, description, width_px, height_px,
                provider, is_enabled
         FROM ad_placements
         WHERE provider <> 'adsense'
           AND (is_enabled = 1 OR id = :current_id)
         ORDER BY sort_order ASC, placement_name ASC"
    );
    $placementQuery->execute([':current_id' => (int) $advertisement['placement_id']]);
    $placements = $placementQuery->fetchAll(PDO::FETCH_ASSOC);

    $paymentQuery = $pdo->prepare(
        "SELECT amount, currency, payment_method, reference, payment_date, created_at
         FROM ad_payments
         WHERE advertisement_id = :id
         ORDER BY COALESCE(payment_date, created_at) DESC, id DESC"
    );
    $paymentQuery->execute([':id' => $advertisementId]);
    $paymentHistory = $paymentQuery->fetchAll(PDO::FETCH_ASSOC);

    $paidQuery = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0)
         FROM ad_payments
         WHERE advertisement_id = :id"
    );
    $paidQuery->execute([':id' => $advertisementId]);
    $totalPaid = (float) $paidQuery->fetchColumn();
} catch (PDOException $e) {
    error_log('DSPARROT edit campaign load error: ' . $e->getMessage());
    http_response_code(500);
    exit('The advertisement could not be loaded. Please check the advertising database and try again.');
}

$form = [
    'advertiser_id' => (string) $advertisement['advertiser_id'],
    'title' => (string) $advertisement['title'],
    'destination_url' => (string) $advertisement['destination_url'],
    'alt_text' => (string) ($advertisement['alt_text'] ?? ''),
    'placement_id' => (string) $advertisement['placement_id'],
    'starts_at' => editCampaignDateForInput($advertisement['starts_at']),
    'ends_at' => editCampaignDateForInput($advertisement['ends_at']),
    'price_amount' => number_format((float) $advertisement['price_amount'], 2, '.', ''),
    'currency' => (string) $advertisement['currency'],
    'status' => (string) $advertisement['status'],
    'additional_payment' => '0',
    'payment_method' => '',
    'payment_reference' => '',
    'payment_date' => date('Y-m-d\\TH:i'),
];

$uploadedImagePath = null;
$oldImagePath = (string) $advertisement['image_path'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($form as $key => $default) {
        $form[$key] = trim((string) ($_POST[$key] ?? $default));
    }

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session security token has expired. Refresh the page and try again.';
    }

    if (!ctype_digit($form['advertiser_id']) || (int) $form['advertiser_id'] < 1) {
        $errors[] = 'Select a valid advertiser.';
    }

    if ($form['title'] === '' || mb_strlen($form['title']) > 190) {
        $errors[] = 'Enter an advertisement title (maximum 190 characters).';
    }

    if (!filter_var($form['destination_url'], FILTER_VALIDATE_URL) || !preg_match('/^https?:\\/\\//i', $form['destination_url']) || mb_strlen($form['destination_url']) > 1000) {
        $errors[] = 'Enter a valid destination URL beginning with http:// or https://.';
    }

    if (mb_strlen($form['alt_text']) > 255) {
        $errors[] = 'Alternative text must not exceed 255 characters.';
    }

    if (!ctype_digit($form['placement_id']) || (int) $form['placement_id'] < 1) {
        $errors[] = 'Select a valid advertising placement.';
    }

    $startSql = editCampaignDateToSql($form['starts_at']);
    $endSql = editCampaignDateToSql($form['ends_at']);
    if ($startSql === null) $errors[] = 'Enter a valid campaign start date and time.';
    if ($endSql === null) $errors[] = 'Enter a valid campaign end date and time.';
    if ($startSql !== null && $endSql !== null && strtotime($endSql) <= strtotime($startSql)) {
        $errors[] = 'The campaign end date must be later than the start date.';
    }

    $priceAmount = editCampaignMoney($form['price_amount']);
    $additionalPayment = editCampaignMoney($form['additional_payment']);
    if ($priceAmount === null) $errors[] = 'Enter a valid campaign price with up to two decimal places.';
    if ($additionalPayment === null) $errors[] = 'Enter a valid additional payment amount.';
    if ($additionalPayment !== null && $additionalPayment < 0) $errors[] = 'Payment cannot be negative.';
    if ($priceAmount !== null && $additionalPayment !== null && ($totalPaid + $additionalPayment) > $priceAmount) {
        $errors[] = 'The new payment would exceed the campaign price.';
    }

    $allowedCurrencies = ['NGN', 'USD', 'EUR', 'GBP', 'XOF'];
    if (!in_array($form['currency'], $allowedCurrencies, true)) {
        $errors[] = 'Select a supported campaign currency.';
    } elseif ($totalPaid > 0 && $form['currency'] !== (string) $advertisement['currency']) {
        $errors[] = 'The campaign currency cannot be changed after payments have been recorded. This protects the payment history from mixing currencies.';
    }

    $allowedStatuses = ['draft', 'pending', 'active', 'paused', 'completed', 'cancelled'];
    if (!in_array($form['status'], $allowedStatuses, true)) {
        $errors[] = 'Select a valid campaign status.';
    }

    if ($additionalPayment > 0) {
        if ($form['payment_method'] === '' || mb_strlen($form['payment_method']) > 100) {
            $errors[] = 'Enter the payment method for the additional payment.';
        }
        if (mb_strlen($form['payment_reference']) > 190) {
            $errors[] = 'Payment reference must not exceed 190 characters.';
        }
        if (editCampaignDateToSql($form['payment_date']) === null) {
            $errors[] = 'Enter a valid payment date.';
        }
    }

    $selectedPlacement = null;
    foreach ($placements as $placement) {
        if ((int) $placement['id'] === (int) $form['placement_id']) {
            $selectedPlacement = $placement;
            break;
        }
    }
    if (!$selectedPlacement) {
        $errors[] = 'The selected placement is unavailable or assigned to Google AdSense.';
    }

    // A replacement banner is optional when editing an existing campaign.
    $image = $_FILES['advertisement_image'] ?? null;
    if ($image && ($image['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($image['error'] !== UPLOAD_ERR_OK) {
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
    }

    if (!$errors && $image && ($image['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $uploadDirectory = dirname(__DIR__) . '/uploads/advertisements';
        if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
            $errors[] = 'The advertisement upload folder could not be created. Check folder permissions.';
        } elseif (!is_writable($uploadDirectory)) {
            $errors[] = 'The advertisement upload folder is not writable. Check folder permissions.';
        } else {
            $newFileName = 'ad_' . bin2hex(random_bytes(16)) . '.' . $allowedImageTypes[$mimeType];
            $destination = $uploadDirectory . '/' . $newFileName;
            if (!move_uploaded_file($image['tmp_name'], $destination)) {
                $errors[] = 'The replacement banner image could not be saved.';
            } else {
                $uploadedImagePath = 'uploads/advertisements/' . $newFileName;
            }
        }
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            // Lock the campaign and re-read its current placement and price-related records.
            $lockCampaign = $pdo->prepare(
                "SELECT id, placement_id, image_path FROM advertisements WHERE id = :id FOR UPDATE"
            );
            $lockCampaign->execute([':id' => $advertisementId]);
            $lockedCampaign = $lockCampaign->fetch(PDO::FETCH_ASSOC);
            if (!$lockedCampaign) {
                throw new RuntimeException('This advertisement no longer exists.');
            }

            $advertiserCheck = $pdo->prepare(
                "SELECT id FROM advertisers WHERE id = :id LIMIT 1"
            );
            $advertiserCheck->execute([':id' => (int) $form['advertiser_id']]);
            if (!$advertiserCheck->fetchColumn()) {
                throw new RuntimeException('The selected advertiser could not be found.');
            }

            $placementCheck = $pdo->prepare(
                "SELECT provider, is_enabled FROM ad_placements WHERE id = :id FOR UPDATE"
            );
            $placementCheck->execute([':id' => (int) $form['placement_id']]);
            $lockedPlacement = $placementCheck->fetch(PDO::FETCH_ASSOC);
            if (!$lockedPlacement || ($lockedPlacement['provider'] === 'adsense') || ((int) $lockedPlacement['is_enabled'] !== 1 && (int) $form['placement_id'] !== (int) $lockedCampaign['placement_id'])) {
                throw new RuntimeException('The selected placement is no longer available for direct advertising.');
            }

            $paidCheck = $pdo->prepare(
                "SELECT COALESCE(SUM(amount), 0) FROM ad_payments WHERE advertisement_id = :id"
            );
            $paidCheck->execute([':id' => $advertisementId]);
            $currentPaid = (float) $paidCheck->fetchColumn();
            if (($currentPaid + $additionalPayment) > $priceAmount) {
                throw new RuntimeException('The recorded payments exceed the updated campaign price.');
            }

            $newTotalPaid = $currentPaid + $additionalPayment;
            $paymentStatus = $priceAmount <= 0 || $newTotalPaid + 0.00001 >= $priceAmount
                ? 'paid'
                : ($newTotalPaid > 0 ? 'partial' : 'unpaid');
            if ($form['status'] === 'active' && $paymentStatus !== 'paid') {
                throw new RuntimeException('A campaign can only be active after its full price has been paid. Record the remaining payment or choose another status.');
            }

            $imagePathToSave = $uploadedImagePath ?? (string) $lockedCampaign['image_path'];
            $update = $pdo->prepare(
                "UPDATE advertisements
                 SET advertiser_id = :advertiser_id,
                     placement_id = :placement_id,
                     title = :title,
                     image_path = :image_path,
                     destination_url = :destination_url,
                     alt_text = :alt_text,
                     starts_at = :starts_at,
                     ends_at = :ends_at,
                     price_amount = :price_amount,
                     currency = :currency,
                     payment_status = :payment_status,
                     status = :status
                 WHERE id = :id"
            );
            $update->execute([
                ':advertiser_id' => (int) $form['advertiser_id'],
                ':placement_id' => (int) $form['placement_id'],
                ':title' => $form['title'],
                ':image_path' => $imagePathToSave,
                ':destination_url' => $form['destination_url'],
                ':alt_text' => $form['alt_text'] !== '' ? $form['alt_text'] : null,
                ':starts_at' => $startSql,
                ':ends_at' => $endSql,
                ':price_amount' => number_format($priceAmount, 2, '.', ''),
                ':currency' => $form['currency'],
                ':payment_status' => $paymentStatus,
                ':status' => $form['status'],
                ':id' => $advertisementId,
            ]);

            if ($additionalPayment > 0) {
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
                    ':amount' => number_format($additionalPayment, 2, '.', ''),
                    ':currency' => $form['currency'],
                    ':payment_method' => $form['payment_method'],
                    ':reference' => $form['payment_reference'] !== '' ? $form['payment_reference'] : null,
                    ':payment_date' => editCampaignDateToSql($form['payment_date']),
                    ':notes' => 'Additional payment recorded while editing the campaign.',
                    ':recorded_by' => (int) $admin['id'],
                ]);
            }

            if ($lockedPlacement['provider'] === 'none') {
                $providerUpdate = $pdo->prepare("UPDATE ad_placements SET provider = 'direct' WHERE id = :id");
                $providerUpdate->execute([':id' => (int) $form['placement_id']]);
            }

            $pdo->commit();

            // Remove the previous image only after the database update commits.
            if ($uploadedImagePath !== null && $oldImagePath !== '' && $oldImagePath !== $uploadedImagePath) {
                $oldImageAbsolute = dirname(__DIR__) . '/' . ltrim($oldImagePath, '/\\');
                if (is_file($oldImageAbsolute)) @unlink($oldImageAbsolute);
            }

            header('Location: advertisements.php?updated=1');
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($uploadedImagePath !== null) {
                $newImageAbsolute = dirname(__DIR__) . '/' . $uploadedImagePath;
                if (is_file($newImageAbsolute)) @unlink($newImageAbsolute);
            }
            error_log('DSPARROT campaign update error: ' . $e->getMessage());
            $errors[] = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'The advertisement could not be updated. Please try again.';
        }
    } elseif ($uploadedImagePath !== null) {
        $newImageAbsolute = dirname(__DIR__) . '/' . $uploadedImagePath;
        if (is_file($newImageAbsolute)) @unlink($newImageAbsolute);
    }
}

// Refresh the payment history and totals after validation errors or form submission.
try {
    $paymentQuery = $pdo->prepare(
        "SELECT amount, currency, payment_method, reference, payment_date, created_at
         FROM ad_payments WHERE advertisement_id = :id
         ORDER BY COALESCE(payment_date, created_at) DESC, id DESC"
    );
    $paymentQuery->execute([':id' => $advertisementId]);
    $paymentHistory = $paymentQuery->fetchAll(PDO::FETCH_ASSOC);
    $paidQuery = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM ad_payments WHERE advertisement_id = :id");
    $paidQuery->execute([':id' => $advertisementId]);
    $totalPaid = (float) $paidQuery->fetchColumn();
} catch (PDOException $e) {
    error_log('DSPARROT payment history refresh error: ' . $e->getMessage());
}

$balanceDue = max(0, (float) $form['price_amount'] - $totalPaid);
$currencyLabels = [
    'NGN' => 'NGN — Nigerian Naira',
    'USD' => 'USD — US Dollar',
    'EUR' => 'EUR — Euro',
    'GBP' => 'GBP — British Pound',
    'XOF' => 'XOF — West African CFA Franc',
];
$statusLabels = [
    'draft' => 'Draft',
    'pending' => 'Pending approval',
    'active' => 'Active',
    'paused' => 'Paused',
    'completed' => 'Completed',
    'cancelled' => 'Cancelled',
];

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Advertisement | DSPARROT Admin</title>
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
        .form-layout { display: grid; grid-template-columns: minmax(0, 1fr) 310px; gap: 22px; align-items: start; }
        .form-main, .side-card { background: #fff; border: 1px solid #edf0f5; border-radius: 10px; }
        .form-main { padding: 25px; }
        .side-card { padding: 21px; margin-bottom: 18px; }
        .section-title { margin: 0 0 20px; padding-bottom: 14px; border-bottom: 1px solid #edf0f5; color: #172033; font-size: 17px; }
        .form-section + .form-section { margin-top: 29px; }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 17px; }
        .field { min-width: 0; }
        .field.full { grid-column: 1 / -1; }
        label { display: block; margin-bottom: 8px; color: #334155; font-size: 12px; font-weight: 700; }
        input, select { width: 100%; min-height: 43px; padding: 11px 12px; border: 1px solid #dbe2ea; border-radius: 7px; background: #fff; color: #172033; font: inherit; font-size: 13px; outline: none; }
        input:focus, select:focus { border-color: #526d9b; box-shadow: 0 0 0 3px rgba(38,59,96,.08); }
        .help { margin-top: 6px; color: #94a3b8; font-size: 11px; line-height: 1.5; }
        .notice, .error-box { padding: 14px 16px; border-radius: 8px; margin-bottom: 18px; font-size: 13px; line-height: 1.6; }
        .notice { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; }
        .error-box { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
        .current-image { display: block; max-width: 100%; max-height: 190px; margin-top: 10px; border: 1px solid #e2e8f0; border-radius: 7px; object-fit: contain; background: #f8fafc; }
        .image-preview { display: none; max-width: 100%; max-height: 190px; margin-top: 10px; border: 1px solid #e2e8f0; border-radius: 7px; object-fit: contain; }
        .summary-row { display: flex; justify-content: space-between; gap: 12px; padding: 10px 0; border-bottom: 1px solid #edf0f5; font-size: 12px; }
        .summary-row:last-child { border-bottom: 0; }
        .summary-row span:first-child { color: #64748b; }
        .summary-row strong { color: #172033; text-align: right; overflow-wrap: anywhere; }
        .history-list { margin: 0; padding: 0; list-style: none; }
        .history-list li { padding: 11px 0; border-bottom: 1px solid #edf0f5; font-size: 12px; line-height: 1.5; }
        .history-list li:last-child { border-bottom: 0; }
        .history-list strong { display: block; color: #172033; }
        .history-list span { color: #64748b; }
        .side-card h3 { margin: 0 0 14px; color: #172033; font-size: 15px; }
        .side-card p { margin: 0 0 10px; color: #64748b; font-size: 12px; line-height: 1.6; }
        .form-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 25px; }
        @media(max-width: 1100px) { .form-layout { grid-template-columns: 1fr; } }
        @media(max-width: 650px) {
            .main { margin-left: 0; padding: 20px 14px; }
            .topbar { align-items: flex-start; flex-direction: column; }
            .topbar h1 { font-size: 21px; }
            .form-main { padding: 18px; }
            .form-grid { grid-template-columns: 1fr; }
            .field.full { grid-column: auto; }
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>
<main class="main">
    <div class="topbar">
        <div>
            <h1>Edit Advertisement</h1>
            <div class="welcome">Update campaign details, schedule, creative and payment records.</div>
        </div>
        <a class="btn" href="advertisements.php">← Back to Advertisements</a>
    </div>

    <?php if ($errors): ?>
        <div class="error-box">
            <strong>Please correct the following:</strong>
            <ul><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <div class="notice">
        Editing a campaign does not erase its payment history or performance counts. A new payment entered below is added as a separate payment record. The existing banner stays in place unless you upload a replacement.
    </div>

    <form method="POST" enctype="multipart/form-data" class="form-layout">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <div class="form-main">
            <section class="form-section">
                <h2 class="section-title">Advertiser & Campaign</h2>
                <div class="form-grid">
                    <div class="field full">
                        <label for="advertiser_id">Advertiser</label>
                        <select name="advertiser_id" id="advertiser_id" required>
                            <?php foreach ($advertisers as $advertiser): ?>
                                <option value="<?= (int) $advertiser['id'] ?>" <?= $form['advertiser_id'] === (string) $advertiser['id'] ? 'selected' : '' ?>>
                                    <?= e($advertiser['company_name']) ?><?= $advertiser['status'] === 'inactive' ? ' (Inactive account)' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field full">
                        <label for="title">Campaign title</label>
                        <input type="text" id="title" name="title" maxlength="190" required value="<?= e($form['title']) ?>">
                    </div>
                    <div class="field full">
                        <label for="destination_url">Destination URL</label>
                        <input type="url" id="destination_url" name="destination_url" maxlength="1000" required value="<?= e($form['destination_url']) ?>">
                        <div class="help">Visitors are sent to this address when they click the banner.</div>
                    </div>
                    <div class="field full">
                        <label for="advertisement_image">Replace banner image (optional)</label>
                        <input type="file" id="advertisement_image" name="advertisement_image" accept=".jpg,.jpeg,.png,.gif,.webp,image/jpeg,image/png,image/gif,image/webp">
                        <div class="help">JPG, PNG, GIF or WEBP. Maximum 5 MB. Leave empty to keep the current banner.</div>
                        <img class="current-image" src="../<?= e(ltrim($oldImagePath, '/')) ?>" alt="Current advertisement banner">
                        <img id="imagePreview" class="image-preview" alt="Replacement banner preview">
                    </div>
                    <div class="field full">
                        <label for="alt_text">Image alternative text</label>
                        <input type="text" id="alt_text" name="alt_text" maxlength="255" value="<?= e($form['alt_text']) ?>">
                    </div>
                </div>
            </section>

            <section class="form-section">
                <h2 class="section-title">Placement & Schedule</h2>
                <div class="form-grid">
                    <div class="field full">
                        <label for="placement_id">Website placement</label>
                        <select name="placement_id" id="placement_id" required>
                            <?php foreach ($placements as $placement): ?>
                                <option value="<?= (int) $placement['id'] ?>" <?= $form['placement_id'] === (string) $placement['id'] ? 'selected' : '' ?>>
                                    <?= e($placement['placement_name']) ?> — <?= e(ucfirst($placement['page_location'])) ?> (<?= e(editPlacementDimensions($placement)) ?>)<?= (int) $placement['is_enabled'] !== 1 ? ' (Currently disabled)' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="help">Google AdSense placements cannot be assigned to direct company campaigns.</div>
                    </div>
                    <div class="field">
                        <label for="starts_at">Campaign starts</label>
                        <input type="datetime-local" id="starts_at" name="starts_at" required value="<?= e($form['starts_at']) ?>">
                    </div>
                    <div class="field">
                        <label for="ends_at">Campaign ends</label>
                        <input type="datetime-local" id="ends_at" name="ends_at" required value="<?= e($form['ends_at']) ?>">
                    </div>
                </div>
            </section>

            <section class="form-section">
                <h2 class="section-title">Pricing & Campaign Status</h2>
                <div class="form-grid">
                    <div class="field">
                        <label for="price_amount">Campaign price</label>
                        <input type="number" id="price_amount" name="price_amount" min="0" step="0.01" required value="<?= e($form['price_amount']) ?>">
                    </div>
                    <div class="field">
                        <label for="currency">Currency</label>
                        <select id="currency" name="currency" required>
                            <?php foreach ($currencyLabels as $code => $label): ?>
                                <option value="<?= e($code) ?>" <?= $form['currency'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="status">Campaign status</label>
                        <select id="status" name="status" required>
                            <?php foreach ($statusLabels as $code => $label): ?>
                                <option value="<?= e($code) ?>" <?= $form['status'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="help">Active campaigns require full payment and must be within their scheduled dates to serve.</div>
                    </div>
                </div>
            </section>

            <section class="form-section">
                <h2 class="section-title">Record an Additional Payment</h2>
                <div class="form-grid">
                    <div class="field">
                        <label for="additional_payment">Additional amount received</label>
                        <input type="number" id="additional_payment" name="additional_payment" min="0" step="0.01" value="<?= e($form['additional_payment']) ?>">
                        <div class="help">Enter 0 if no new payment has been received.</div>
                    </div>
                    <div class="field">
                        <label for="payment_method">Payment method</label>
                        <input type="text" id="payment_method" name="payment_method" maxlength="100" value="<?= e($form['payment_method']) ?>" placeholder="Bank transfer, cash, etc.">
                    </div>
                    <div class="field">
                        <label for="payment_reference">Payment reference</label>
                        <input type="text" id="payment_reference" name="payment_reference" maxlength="190" value="<?= e($form['payment_reference']) ?>">
                    </div>
                    <div class="field">
                        <label for="payment_date">Payment date</label>
                        <input type="datetime-local" id="payment_date" name="payment_date" value="<?= e($form['payment_date']) ?>">
                    </div>
                </div>
            </section>

            <div class="form-actions">
                <a href="advertisements.php" class="btn">Cancel</a>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </div>

        <aside>
            <div class="side-card">
                <h3>Payment summary</h3>
                <div class="summary-row"><span>Campaign price</span><strong><?= e($form['currency']) ?> <?= number_format((float) $form['price_amount'], 2) ?></strong></div>
                <div class="summary-row"><span>Total received</span><strong><?= e($form['currency']) ?> <?= number_format($totalPaid, 2) ?></strong></div>
                <div class="summary-row"><span>Balance due</span><strong><?= e($form['currency']) ?> <?= number_format($balanceDue, 2) ?></strong></div>
                <div class="summary-row"><span>Payment status</span><strong><?= e(ucfirst($balanceDue <= 0 && $totalPaid > 0 ? 'paid' : ($totalPaid > 0 ? 'partial' : 'unpaid'))) ?></strong></div>
            </div>
            <div class="side-card">
                <h3>Payment history</h3>
                <?php if ($paymentHistory): ?>
                    <ul class="history-list">
                        <?php foreach ($paymentHistory as $payment): ?>
                            <li>
                                <strong><?= e($payment['currency']) ?> <?= number_format((float) $payment['amount'], 2) ?></strong>
                                <span><?= e($payment['payment_method'] ?: 'Payment') ?> · <?= e($payment['payment_date'] ?: $payment['created_at']) ?></span>
                                <?php if (!empty($payment['reference'])): ?><span>Reference: <?= e($payment['reference']) ?></span><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p>No payments have been recorded for this campaign.</p>
                <?php endif; ?>
            </div>
            <div class="side-card">
                <h3>Campaign performance</h3>
                <div class="summary-row"><span>Impressions</span><strong><?= number_format((int) $advertisement['impressions']) ?></strong></div>
                <div class="summary-row"><span>Clicks</span><strong><?= number_format((int) $advertisement['clicks']) ?></strong></div>
                <div class="summary-row"><span>Created</span><strong><?= e(date('d M Y', strtotime($advertisement['created_at']))) ?></strong></div>
            </div>
        </aside>
    </form>
</main>
<script>
const imageInput = document.getElementById('advertisement_image');
const imagePreview = document.getElementById('imagePreview');
let previewUrl = null;
imageInput.addEventListener('change', function () {
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    const file = this.files && this.files[0];
    if (!file) {
        imagePreview.removeAttribute('src');
        imagePreview.style.display = 'none';
        return;
    }
    previewUrl = URL.createObjectURL(file);
    imagePreview.src = previewUrl;
    imagePreview.style.display = 'block';
});
</script>
</body>
</html>
