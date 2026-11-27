<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/mail.php';

// Contact messages and replies are Super Admin-only.
$admin = requireSuperAdmin($pdo);

function messageViewEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function loadContactMessage(PDO $pdo, int $messageId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM contact_messages WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $messageId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

// Accept only a scalar positive message ID.
$rawMessageId = $_GET['id'] ?? $_POST['message_id'] ?? null;

if (
    !is_string($rawMessageId) ||
    !ctype_digit($rawMessageId) ||
    (int) $rawMessageId < 1
) {
    header('Location: messages.php');
    exit;
}

$messageId = (int) $rawMessageId;
$message = loadContactMessage($pdo, $messageId);

if (!$message) {
    header('Location: messages.php');
    exit;
}

$successMessage = '';
$errorMessage = '';
$replyText = '';

// Use a session flash message after redirect rather than trusting a URL parameter.
if (
    isset($_SESSION['message_view_success']) &&
    is_string($_SESSION['message_view_success'])
) {
    $successMessage = $_SESSION['message_view_success'];
    unset($_SESSION['message_view_success']);
}

// Process replies only through POST with a valid CSRF token.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    $postedId = $_POST['message_id'] ?? null;
    $rawReply = $_POST['reply'] ?? null;

    if (!is_string($token) || !verifyCsrfToken($token)) {
        $errorMessage = 'Your session has expired. Please refresh and try again.';
    } elseif (
        !is_string($postedId) ||
        !ctype_digit($postedId) ||
        (int) $postedId !== $messageId
    ) {
        $errorMessage = 'Invalid message selected. Please refresh and try again.';
    } elseif (!is_string($rawReply)) {
        $errorMessage = 'Please enter a valid reply.';
    } else {
        $replyText = trim($rawReply);

        if ($replyText === '') {
            $errorMessage = 'Please write your reply before sending.';
        } elseif (strlen($replyText) > 60000 || mb_strlen($replyText, 'UTF-8') > 20000) {
            $errorMessage = 'Your reply is too long. Please keep it under 20,000 characters.';
        } elseif (!filter_var($message['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
            $errorMessage = 'The sender email address is invalid. The reply cannot be sent.';
        } elseif (preg_match('/[\r\n\x00-\x1F\x7F]/', (string) ($message['subject'] ?? ''))) {
            $errorMessage = 'The message subject contains invalid characters.';
        } else {
            try {
                // Prevent a replay of the same POST from the same session.
                // PHP's normal session locking serializes requests for this session.
                $submissionKey = 'message_reply_submitted_' . $messageId;

                if (!empty($_SESSION[$submissionKey])) {
                    $errorMessage = 'This reply has already been submitted. Refresh the page and check the reply history before trying again.';
                } else {
                    $_SESSION[$submissionKey] = true;

                    try {
                        $mail = createMailer();
                        $mail->addAddress(
                            (string) $message['email'],
                            (string) ($message['name'] ?? '')
                        );
                        $mail->Subject = 'Re: ' . trim((string) $message['subject']);

                        $safeName = messageViewEscape($message['name'] ?? '');
                        $safeSubject = messageViewEscape($message['subject'] ?? '');
                        $formattedReply = nl2br(messageViewEscape($replyText));

                        $mail->Body = '
                            <div style="font-family:Arial,sans-serif;max-width:650px;margin:auto;color:#1f2937;line-height:1.7;">
                                <div style="background:#172033;padding:25px;color:#ffffff;">
                                    <h2 style="margin:0;letter-spacing:2px;">DSPARROT</h2>
                                    <p style="margin:6px 0 0;color:#cbd5e1;">A response to your enquiry</p>
                                </div>
                                <div style="padding:25px;background:#ffffff;">
                                    <p>Hello ' . $safeName . ',</p>
                                    <div style="margin:20px 0;">' . $formattedReply . '</div>
                                    <p>Thank you for contacting DSPARROT.</p>
                                    <p>Best regards,<br><strong>DSPARROT Editorial Team</strong></p>
                                </div>
                                <div style="background:#f4f6fa;padding:15px;text-align:center;font-size:12px;color:#64748b;">
                                    This email was sent in response to your enquiry: ' . $safeSubject . '
                                </div>
                            </div>
                        ';

                        $mail->AltBody =
                            "Hello " . (string) ($message['name'] ?? '') . ",\n\n" .
                            $replyText .
                            "\n\nThank you for contacting DSPARROT.\n\nBest regards,\nDSPARROT Editorial Team";

                        // SMTP delivery and database storage cannot be one atomic transaction.
                        // If saving fails after sending, do not automatically resend.
                        $mail->send();

                        $update = $pdo->prepare(
                            "UPDATE contact_messages
                             SET admin_reply = :reply, replied_at = NOW(), status = 'replied'
                             WHERE id = :id"
                        );
                        $update->execute([
                            ':reply' => $replyText,
                            ':id' => $messageId
                        ]);

                        if ($update->rowCount() !== 1) {
                            throw new RuntimeException('The email was sent, but the message record was not updated.');
                        }

                        unset($_SESSION[$submissionKey]);
                        $_SESSION['message_view_success'] = 'Your reply was sent successfully.';

                        header('Location: message-view.php?id=' . $messageId);
                        exit;
                    } catch (Throwable $exception) {
                        // Keep the submission marker if SMTP may have accepted the email
                        // or if the database failed after delivery. This reduces accidental duplicates.
                        error_log('DSPARROT message reply processing failed: ' . $exception->getMessage());

                        if ($exception instanceof RuntimeException &&
                            $exception->getMessage() === 'The email was sent, but the message record was not updated.') {
                            $errorMessage = 'Your email was sent, but the reply could not be saved. Check the reply history before trying again to avoid sending a duplicate.';
                        } else {
                            $errorMessage = 'Your reply could not be confirmed as sent. Check the message history before trying again. If the problem continues, check the SMTP configuration.';
                        }
                    }
                }
            } catch (Throwable $exception) {
                error_log('DSPARROT email reply setup failed: ' . $exception->getMessage());
                $errorMessage = 'Your reply could not be processed. Please try again later.';
            }
        }
    }
}

// Refresh message data after processing.
$message = loadContactMessage($pdo, $messageId);

if (!$message) {
    header('Location: messages.php');
    exit;
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>View Message | DSPARROT Admin</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f4f6fa;
    color: #1f2937;
}

.sidebar {
    width: 250px;
    background: #172033;
    color: white;
    position: fixed;
    top: 0;
    left: 0;
    bottom: 0;
    padding: 25px 18px;
    overflow-y: auto;
}

.logo {
    font-size: 22px;
    font-weight: bold;
    letter-spacing: 2px;
    padding: 10px 12px 35px;
}

.sidebar a {
    display: block;
    text-decoration: none;
    color: #cbd5e1;
    padding: 13px 14px;
    border-radius: 7px;
    margin-bottom: 7px;
    font-size: 14px;
}

.sidebar a.active,
.sidebar a:hover {
    background: #263b60;
    color: white;
}

.main {
    margin-left: 250px;
    padding: 30px;
}

.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 30px;
}

.topbar h1 {
    margin: 0;
    font-size: 25px;
}

.welcome {
    color: #64748b;
    font-size: 14px;
    margin-top: 8px;
}

.logout {
    color: #dc2626;
    text-decoration: none;
    font-size: 14px;
    font-weight: bold;
    background: none;
    border: 0;
    cursor: pointer;
}

.back-link {
    display: inline-block;
    margin-bottom: 20px;
    color: #2563eb;
    text-decoration: none;
    font-size: 13px;
    font-weight: bold;
}

.message-card,
.reply-card {
    background: white;
    padding: 26px;
    border-radius: 10px;
    border: 1px solid #edf0f5;
    margin-bottom: 22px;
}

.message-heading {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 15px;
    margin-bottom: 25px;
}

.message-heading h2 {
    margin: 0;
    font-size: 21px;
}

.status {
    display: inline-block;
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}

.status.unread {
    background: #fee2e2;
    color: #991b1b;
}

.status.read {
    background: #dbeafe;
    color: #1e40af;
}

.status.replied {
    background: #dcfce7;
    color: #166534;
}

.message-meta {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 20px;
    padding-bottom: 22px;
    border-bottom: 1px solid #edf0f5;
}

.meta-label {
    color: #94a3b8;
    font-size: 11px;
    text-transform: uppercase;
    margin-bottom: 7px;
}

.meta-value {
    font-size: 14px;
    color: #334155;
    font-weight: 600;
    overflow-wrap: anywhere;
}

.message-body {
    padding-top: 23px;
}

.message-body h3,
.reply-card h2 {
    font-size: 16px;
    margin: 0 0 17px;
}

.message-content {
    font-size: 14px;
    line-height: 1.8;
    color: #475569;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.reply-card p {
    color: #64748b;
    font-size: 13px;
    margin-bottom: 20px;
}

.reply-card label {
    display: block;
    font-size: 13px;
    font-weight: bold;
    margin-bottom: 9px;
}

.reply-card textarea {
    width: 100%;
    min-height: 200px;
    padding: 15px;
    border: 1px solid #dbe1ea;
    border-radius: 7px;
    resize: vertical;
    font-family: Arial, sans-serif;
    font-size: 14px;
    line-height: 1.7;
    outline: none;
}

.reply-card textarea:focus {
    border-color: #2563eb;
}

.reply-card button {
    background: #172033;
    color: white;
    border: 0;
    border-radius: 7px;
    padding: 13px 22px;
    font-size: 13px;
    font-weight: bold;
    cursor: pointer;
    margin-top: 17px;
}

.reply-card button:hover {
    background: #263b60;
}

.alert {
    padding: 14px 16px;
    border-radius: 7px;
    margin-bottom: 20px;
    font-size: 13px;
}

.alert.success {
    background: #dcfce7;
    color: #166534;
}

.alert.error {
    background: #fee2e2;
    color: #991b1b;
}

.reply-history {
    background: #f8fafc;
    padding: 20px;
    border-radius: 8px;
    border: 1px solid #edf0f5;
}

.reply-history h3 {
    margin: 0 0 12px;
    font-size: 15px;
}

.reply-history p {
    color: #475569;
    font-size: 13px;
    line-height: 1.8;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.reply-date {
    color: #94a3b8;
    font-size: 12px;
}

@media(max-width: 650px) {

    .sidebar {
        position: relative;
        width: 100%;
        padding: 15px;
    }

    .logo {
        padding: 5px 10px 15px;
    }

    .sidebar a {
        display: inline-block;
        margin: 3px;
        padding: 10px;
    }

    .main {
        margin-left: 0;
        padding: 20px 14px;
    }

    .topbar h1 {
        font-size: 21px;
    }

    .message-card,
    .reply-card {
        padding: 18px;
    }

    .message-meta {
        grid-template-columns: 1fr;
        gap: 15px;
    }

    .message-heading {
        flex-direction: column;
    }
}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>

<main class="main">

    <div class="topbar">

        <div>

            <h1>View Message</h1>

            <div class="welcome">
                Welcome back, <?= messageViewEscape($admin['full_name']) ?>
            </div>

        </div>

        <form method="POST" action="logout.php">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e(csrfToken()) ?>"
            >

            <button type="submit" class="logout">
                Logout
            </button>

        </form>

    </div>


    <a href="messages.php" class="back-link">
        ← Back to Messages
    </a>


    <?php if ($successMessage !== ''): ?>

        <div class="alert success">
            <?= messageViewEscape($successMessage) ?>
        </div>

    <?php endif; ?>


    <?php if ($errorMessage !== ''): ?>

        <div class="alert error">
            <?= messageViewEscape($errorMessage) ?>
        </div>

    <?php endif; ?>


    <!-- ORIGINAL MESSAGE -->

    <div class="message-card">

        <div class="message-heading">

            <h2><?= messageViewEscape($message['subject']) ?></h2>

            <span class="status <?= messageViewEscape($message['status']) ?>">
                <?= messageViewEscape(ucfirst($message['status'])) ?>
            </span>

        </div>


        <div class="message-meta">

            <div>

                <div class="meta-label">Sender</div>

                <div class="meta-value">
                    <?= messageViewEscape($message['name']) ?>
                </div>

            </div>


            <div>

                <div class="meta-label">Email Address</div>

                <div class="meta-value">
                    <?= messageViewEscape($message['email']) ?>
                </div>

            </div>


            <div>

                <div class="meta-label">Date Received</div>

                <div class="meta-value">
                    <?= messageViewEscape(date(
                        'd M Y, h:i A',
                        strtotime($message['created_at'])
                    )) ?>
                </div>

            </div>


            <div>

                <div class="meta-label">Message Status</div>

                <div class="meta-value">
                    <?= messageViewEscape(ucfirst($message['status'])) ?>
                </div>

            </div>

        </div>


        <div class="message-body">

            <h3>Message Content</h3>

            <div class="message-content">
                <?= messageViewEscape($message['message']) ?>
            </div>

        </div>

    </div>


    <!-- PREVIOUS REPLY -->

    <?php if (!empty($message['admin_reply'])): ?>

        <div class="message-card">

            <h3>Previous Reply</h3>

            <div class="reply-history">

                <div class="reply-date">

                    Sent on
                    <?= messageViewEscape(date(
                        'd M Y, h:i A',
                        strtotime($message['replied_at'])
                    )) ?>

                </div>

                <p><?= messageViewEscape($message['admin_reply']) ?></p>

            </div>

        </div>

    <?php endif; ?>


    <!-- REPLY FORM -->

    <div class="reply-card">

        <h2>Reply to this Message</h2>

        <p>
            Your response will be sent to
            <strong><?= messageViewEscape($message['email']) ?></strong>
            using DSPARROT Gmail SMTP.
        </p>


        <form method="POST" action="message-view.php?id=<?= (int) $messageId ?>">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e(csrfToken()) ?>"
            >

            <input
                type="hidden"
                name="message_id"
                value="<?= (int) $messageId ?>"
            >

            <label for="reply">Your Reply</label>

            <textarea
                name="reply"
                id="reply"
                placeholder="Write your response to the reader here..."
                required
                maxlength="20000"
            ><?= messageViewEscape($replyText) ?></textarea>


            <button type="submit">
                Send Reply →
            </button>

        </form>

    </div>

</main>

</body>
</html>
