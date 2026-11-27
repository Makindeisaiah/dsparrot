<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

// Contact messages are restricted to Super Admins.
$admin = requireSuperAdmin($pdo);

function messagesEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$successMessage = '';
$errorMessage = '';

// Process all message changes through POST with CSRF validation.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    $action = $_POST['action'] ?? null;
    $rawMessageId = $_POST['message_id'] ?? null;

    if (!is_string($token) || !verifyCsrfToken($token)) {
        $errorMessage = 'Your session has expired. Please refresh the page and try again.';
    } elseif (
        !is_string($action) ||
        !in_array($action, ['update_status', 'delete'], true) ||
        !is_string($rawMessageId) ||
        $rawMessageId === '' ||
        strlen($rawMessageId) > 10 ||
        !ctype_digit($rawMessageId)
    ) {
        $errorMessage = 'Invalid request. Please try again.';
    } else {
        $messageId = (int) $rawMessageId;

        if ($messageId < 1) {
            $errorMessage = 'Invalid message selected.';
        } else {
            try {
                if ($action === 'update_status') {
                    $newStatus = $_POST['status'] ?? null;

                    if (!is_string($newStatus) || !in_array($newStatus, ['read', 'replied'], true)) {
                        throw new RuntimeException('Invalid message status.');
                    }

                    // Update only an existing message; status values are allowlisted above.
                    $stmt = $pdo->prepare(
                        'UPDATE contact_messages SET status = :status WHERE id = :id'
                    );
                    $stmt->execute([
                        ':status' => $newStatus,
                        ':id' => $messageId
                    ]);

                    if ($stmt->rowCount() === 1) {
                        $successMessage = 'Message status updated successfully.';
                    } else {
                        // MySQL may report zero changed rows when the requested status is already set.
                        $check = $pdo->prepare('SELECT id FROM contact_messages WHERE id = :id LIMIT 1');
                        $check->execute([':id' => $messageId]);

                        if ($check->fetchColumn()) {
                            $successMessage = 'Message status is already up to date.';
                        } else {
                            $errorMessage = 'The selected message could not be found.';
                        }
                    }
                } elseif ($action === 'delete') {
                    $stmt = $pdo->prepare('DELETE FROM contact_messages WHERE id = :id');
                    $stmt->execute([':id' => $messageId]);

                    if ($stmt->rowCount() === 1) {
                        $successMessage = 'Message deleted successfully.';
                    } else {
                        $errorMessage = 'The message could not be deleted. It may have already been removed.';
                    }
                }
            } catch (RuntimeException $exception) {
                $errorMessage = $exception->getMessage();
            } catch (Throwable $exception) {
                error_log('DSPARROT admin messages action failed: ' . $exception->getMessage());
                $errorMessage = 'We could not complete that action. Please try again later.';
            }
        }
    }
}

// Message statistics and inbox data.
try {
    $totalMessages = (int) $pdo->query('SELECT COUNT(*) FROM contact_messages')->fetchColumn();
    $unreadMessages = (int) $pdo->query("SELECT COUNT(*) FROM contact_messages WHERE status = 'unread'")->fetchColumn();
    $readMessages = (int) $pdo->query("SELECT COUNT(*) FROM contact_messages WHERE status = 'read'")->fetchColumn();
    $repliedMessages = (int) $pdo->query("SELECT COUNT(*) FROM contact_messages WHERE status = 'replied'")->fetchColumn();

    $messages = $pdo->query("
        SELECT id, name, email, subject, message, status, created_at
        FROM contact_messages
        ORDER BY CASE
            WHEN status = 'unread' THEN 1
            WHEN status = 'read' THEN 2
            ELSE 3
        END, created_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('DSPARROT admin messages page load failed: ' . $exception->getMessage());
    $totalMessages = 0;
    $unreadMessages = 0;
    $readMessages = 0;
    $repliedMessages = 0;
    $messages = [];
    $errorMessage = 'Messages could not be loaded right now. Please refresh the page.';
}

?>


<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Messages | DSPARROT Admin</title>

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

.stats {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 18px;
    margin-bottom: 25px;
}

.stat-card {
    background: white;
    padding: 22px;
    border-radius: 10px;
    border: 1px solid #edf0f5;
}

.stat-card p {
    color: #64748b;
    font-size: 13px;
    margin: 0 0 14px;
}

.stat-card h2 {
    font-size: 27px;
    margin: 0;
    color: #172033;
}

.section {
    background: white;
    padding: 24px;
    border-radius: 10px;
    border: 1px solid #edf0f5;
    overflow-x: auto;
}

.section-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 22px;
}

.section-heading h2 {
    font-size: 18px;
    margin: 0;
}

.message-count {
    color: #64748b;
    font-size: 13px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 750px;
}

th,
td {
    text-align: left;
    padding: 15px 12px;
    border-bottom: 1px solid #edf0f5;
    font-size: 13px;
    vertical-align: middle;
}

th {
    color: #64748b;
    font-weight: 600;
    background: #fafbfc;
}

tr.unread-row {
    background: #f8faff;
}

.sender-name {
    font-weight: bold;
    color: #172033;
}

.sender-email {
    display: block;
    color: #64748b;
    font-size: 12px;
    margin-top: 5px;
}

.subject {
    color: #334155;
    font-weight: 600;
}

.message-preview {
    color: #64748b;
    margin-top: 5px;
    max-width: 230px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.status {
    display: inline-block;
    padding: 6px 10px;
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

.actions {
    display: flex;
    align-items: center;
    gap: 7px;
    flex-wrap: wrap;
}

.action-button {
    border: 0;
    padding: 7px 10px;
    border-radius: 5px;
    cursor: pointer;
    font-size: 11px;
    font-weight: bold;
}

.view-button {
    background: #172033;
    color: #ffffff;
    text-decoration: none;
    display: inline-block;
    padding: 7px 10px;
    border-radius: 5px;
    font-size: 11px;
    font-weight: bold;
}

.view-button:hover {
    background: #263b60;
}

.read-button {
    background: #dbeafe;
    color: #1e40af;
}

.replied-button {
    background: #dcfce7;
    color: #166534;
}

.delete-button {
    background: #fee2e2;
    color: #991b1b;
}

.action-button:hover {
    opacity: 0.8;
}

.alert {
    padding: 13px 16px;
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

.empty {
    color: #94a3b8;
    padding: 35px 0;
    text-align: center;
    font-size: 14px;
}

@media(max-width: 1000px) {
    .stats {
        grid-template-columns: repeat(2, 1fr);
    }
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

    .stats {
        gap: 10px;
    }

    .stat-card {
        padding: 16px;
    }

    .stat-card h2 {
        font-size: 23px;
    }

    .topbar h1 {
        font-size: 21px;
    }

    .section {
        padding: 16px;
    }
}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>

<main class="main">

    <div class="topbar">

        <div>

            <h1>Contact Messages</h1>

            <div class="welcome">
                Welcome back, <?= messagesEscape($admin['full_name']) ?>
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


    <!-- NOTIFICATIONS -->

    <?php if ($successMessage !== ''): ?>

        <div class="alert success">
            <?= messagesEscape($successMessage) ?>
        </div>

    <?php endif; ?>


    <?php if ($errorMessage !== ''): ?>

        <div class="alert error">
            <?= messagesEscape($errorMessage) ?>
        </div>

    <?php endif; ?>


    <!-- MESSAGE STATISTICS -->

    <div class="stats">

        <div class="stat-card">
            <p>Total Messages</p>
            <h2><?= number_format($totalMessages) ?></h2>
        </div>

        <div class="stat-card">
            <p>Unread Messages</p>
            <h2><?= number_format($unreadMessages) ?></h2>
        </div>

        <div class="stat-card">
            <p>Read Messages</p>
            <h2><?= number_format($readMessages) ?></h2>
        </div>

        <div class="stat-card">
            <p>Replied Messages</p>
            <h2><?= number_format($repliedMessages) ?></h2>
        </div>

    </div>


    <!-- MESSAGES TABLE -->

    <div class="section">

        <div class="section-heading">

            <h2>All Contact Messages</h2>

            <span class="message-count">
                <?= number_format($totalMessages) ?> messages
            </span>

        </div>


        <?php if (!empty($messages)): ?>

            <table>

                <thead>

                    <tr>
                        <th>Sender</th>
                        <th>Subject</th>
                        <th>Date Received</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>

                </thead>


                <tbody>

                    <?php foreach ($messages as $message): ?>

                        <tr class="<?= $message['status'] === 'unread' ? 'unread-row' : '' ?>">

                            <td>

                                <span class="sender-name">
                                    <?= messagesEscape($message['name']) ?>
                                </span>

                                <span class="sender-email">
                                    <?= messagesEscape($message['email']) ?>
                                </span>

                            </td>


                            <td>

                                <div class="subject">
                                    <?= messagesEscape($message['subject']) ?>
                                </div>

                                <div class="message-preview">
                                    <?= messagesEscape($message['message']) ?>
                                </div>

                            </td>


                            <td>
                                <?= messagesEscape(date(
                                    'd M Y, h:i A',
                                    strtotime($message['created_at'])
                                )) ?>
                            </td>


                            <td>

                                <span class="status <?= messagesEscape($message['status']) ?>">
                                    <?= messagesEscape(ucfirst($message['status'])) ?>
                                </span>

                            </td>


                            <td>

                                <div class="actions">

                                    <!-- VIEW MESSAGE -->

                                    <a
                                        href="message-view.php?id=<?= (int) $message['id'] ?>"
                                        class="view-button"
                                    >
                                        View Message
                                    </a>


                                    <!-- MARK AS READ -->

                                    <?php if ($message['status'] !== 'read'): ?>

                                        <form method="POST">

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e(csrfToken()) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="message_id"
                                                value="<?= (int) $message['id'] ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="update_status"
                                            >

                                            <input
                                                type="hidden"
                                                name="status"
                                                value="read"
                                            >

                                            <button type="submit" class="action-button read-button">
                                                Mark Read
                                            </button>

                                        </form>

                                    <?php endif; ?>


                                    <!-- MARK AS REPLIED -->

                                    <?php if ($message['status'] !== 'replied'): ?>

                                        <form method="POST">

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e(csrfToken()) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="message_id"
                                                value="<?= (int) $message['id'] ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="update_status"
                                            >

                                            <input
                                                type="hidden"
                                                name="status"
                                                value="replied"
                                            >

                                            <button type="submit" class="action-button replied-button">
                                                Replied
                                            </button>

                                        </form>

                                    <?php endif; ?>


                                    <!-- DELETE MESSAGE -->

                                    <form
                                        method="POST"
                                        onsubmit="return confirm('Are you sure you want to delete this message?');"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e(csrfToken()) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="message_id"
                                            value="<?= (int) $message['id'] ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="delete"
                                        >

                                        <button type="submit" class="action-button delete-button">
                                            Delete
                                        </button>

                                    </form>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                </tbody>

            </table>

        <?php else: ?>

            <div class="empty">

                <h3>No messages yet</h3>

                <p>
                    Messages submitted through your website's contact form
                    will appear here.
                </p>

            </div>

        <?php endif; ?>

    </div>

</main>

</body>
</html>
