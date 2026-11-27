<?php
require_once __DIR__ . '/includes/functions.php';

$adId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$adId || $adId < 1) {
    http_response_code(404);
    exit('Advertisement not found.');
}

try {
    $stmt = $pdo->prepare("
        SELECT a.destination_url
        FROM advertisements a
        INNER JOIN ad_placements p ON p.id = a.placement_id
        WHERE a.id = :id
          AND a.status = 'active'
          AND a.payment_status = 'paid'
          AND a.starts_at <= NOW()
          AND a.ends_at >= NOW()
          AND p.provider = 'direct'
          AND p.is_enabled = 1
        LIMIT 1
    ");
    $stmt->execute([':id' => $adId]);
    $destination = $stmt->fetchColumn();

    if (!$destination || !filter_var($destination, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($destination, PHP_URL_SCHEME)), ['http', 'https'], true)) {
        http_response_code(404);
        exit('Advertisement is no longer available.');
    }

    $visitorHash = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '') . '|' . (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    $event = $pdo->prepare("
        INSERT INTO ad_events (advertisement_id, event_type, visitor_hash, page_url)
        VALUES (:advertisement_id, 'click', :visitor_hash, :page_url)
    ");
    $event->execute([
        ':advertisement_id' => $adId,
        ':visitor_hash' => $visitorHash,
        ':page_url' => substr((string)($_SERVER['HTTP_REFERER'] ?? ''), 0, 1000)
    ]);

    $count = $pdo->prepare("UPDATE advertisements SET clicks = clicks + 1 WHERE id = :id");
    $count->execute([':id' => $adId]);

    header('Location: ' . $destination, true, 302);
    exit;
} catch (PDOException $e) {
    error_log('DSPARROT advertisement click error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to process this advertisement.');
}
