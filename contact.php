<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

// ========================================
// PAGE METADATA
// ========================================

$pageTitle = 'Contact Us | DSPARROT';

$pageDescription = 'Get in touch with DSPARROT for general enquiries, feedback, advertising and business opportunities.';

// ========================================
// FORM STATE
// ========================================

$errors = [];

$old = [
    'name' => '',
    'email' => '',
    'subject' => '',
    'message' => ''
];

// Retrieve flash message after redirect.
$successMessage = isset($_SESSION['contact_success']) && is_string($_SESSION['contact_success'])
    ? $_SESSION['contact_success']
    : '';
unset($_SESSION['contact_success']);

/**
 * Return a trimmed POST value only when it is a string.
 * This prevents crafted array values from causing TypeErrors.
 */
$getPostString = static function (string $key): string {
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
};

/**
 * Count characters safely, with a fallback if mbstring is unavailable.
 */
$contactLength = static function (string $value): int {
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
};

// ========================================
// PROCESS CONTACT FORM
// ========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $old['name'] = $getPostString('name');
    $old['email'] = $getPostString('email');
    $old['subject'] = $getPostString('subject');
    $old['message'] = $getPostString('message');

    // ========================================
    // BASIC SESSION-BASED RATE LIMIT
    // ========================================

    // This slows repeated submissions from the same browser session.
    // Production should also use a persistent IP-based limit.
    $now = time();
    $windowSeconds = 15 * 60;
    $maximumAttempts = 5;

    $contactAttempts = $_SESSION['contact_attempts'] ?? [];
    if (!is_array($contactAttempts)) {
        $contactAttempts = [];
    }

    $contactAttempts = array_values(array_filter(
        $contactAttempts,
        static function ($timestamp) use ($now, $windowSeconds): bool {
            return is_int($timestamp) && $timestamp > ($now - $windowSeconds);
        }
    ));

    if (count($contactAttempts) >= $maximumAttempts) {
        $errors[] = 'You have submitted too many requests. Please wait a little while before trying again.';
    } else {
        $contactAttempts[] = $now;
        $_SESSION['contact_attempts'] = $contactAttempts;
    }

    // ========================================
    // HONEYPOT SPAM PROTECTION
    // ========================================

    $honeypot = $getPostString('contact_middle_name');

    if ($honeypot !== '') {
        $errors[] = 'Your message could not be submitted.';
    }

    // ========================================
    // CSRF VALIDATION
    // ========================================

    $submittedToken = $_POST['csrf_token'] ?? null;

    if (!is_string($submittedToken) || !verifyCsrfToken($submittedToken)) {
        $errors[] = 'Your form session has expired. Please refresh the page and try again.';
    }

    // ========================================
    // INPUT VALIDATION
    // ========================================

    if ($old['name'] === '') {
        $errors[] = 'Please enter your full name.';
    } elseif ($contactLength($old['name']) > 150) {
        $errors[] = 'Your name must not exceed 150 characters.';
    }

    if ($old['email'] === '') {
        $errors[] = 'Please enter your email address.';
    } elseif (
        $contactLength($old['email']) > 190 ||
        !filter_var($old['email'], FILTER_VALIDATE_EMAIL)
    ) {
        $errors[] = 'Please enter a valid email address.';
    }

    if ($old['subject'] === '') {
        $errors[] = 'Please enter a subject.';
    } elseif ($contactLength($old['subject']) > 255) {
        $errors[] = 'Your subject must not exceed 255 characters.';
    }

    if ($old['message'] === '') {
        $errors[] = 'Please enter your message.';
    } elseif ($contactLength($old['message']) > 10000) {
        $errors[] = 'Your message is too long. Please keep it under 10,000 characters.';
    }

    // ========================================
    // SAVE MESSAGE TO DATABASE
    // ========================================

    if (empty($errors)) {
        try {
            $insertStmt = $pdo->prepare("
                INSERT INTO contact_messages
                    (name, email, subject, message)
                VALUES
                    (:name, :email, :subject, :message)
            ");

            $insertStmt->execute([
                ':name' => $old['name'],
                ':email' => $old['email'],
                ':subject' => $old['subject'],
                ':message' => $old['message']
            ]);

            if ($insertStmt->rowCount() !== 1) {
                throw new RuntimeException('Contact message insert did not create a row.');
            }

            // Rotate the CSRF token only after a successful database insert.
            unset($_SESSION['csrf_token']);

            $_SESSION['contact_success'] =
                'Thank you for contacting DSPARROT. Your message has been received successfully.';

            // Prevent duplicate submissions when the page is refreshed.
            header('Location: contact.php');
            exit;

        } catch (Throwable $exception) {
            error_log(
                'DSPARROT contact form error: ' . $exception->getMessage()
            );

            $errors[] = 'We could not submit your message right now. Please try again later.';
        }
    }
}

// ========================================
// LOAD SHARED HEADER
// ========================================

require_once __DIR__ . '/includes/header.php';

?>

<main class="contact-page">

    <div class="container">

        <!-- BREADCRUMB -->

        <div class="category-breadcrumb">

            <a href="index.php">Home</a>

            <span>/</span>

            <span>Contact Us</span>

        </div>


        <!-- CONTACT INTRODUCTION -->

        <section class="contact-hero">

            <span class="contact-kicker">GET IN TOUCH</span>

            <h1>We'd Love to Hear From You.</h1>

            <p>
                Have a question, suggestion, feedback or business enquiry?
                Send us a message and we'll be glad to hear from you.
            </p>

        </section>


        <!-- CONTACT CONTENT -->

        <section class="contact-layout">

            <!-- CONTACT FORM -->

            <div class="contact-form-container">

                <div class="contact-form-heading">

                    <span>CONTACT FORM</span>

                    <h2>Send Us a Message</h2>

                    <p>
                        Fill in the details below to get in touch with our team.
                    </p>

                </div>


                <!-- SUCCESS MESSAGE -->

                <?php if ($successMessage !== ''): ?>

                    <div class="contact-alert contact-success" role="status">

                        <?= e($successMessage) ?>

                    </div>

                <?php endif; ?>


                <!-- ERROR MESSAGES -->

                <?php if (!empty($errors)): ?>

                    <div class="contact-alert contact-error" role="alert">

                        <strong>Please correct the following:</strong>

                        <ul>

                            <?php foreach ($errors as $error): ?>

                                <li><?= e($error) ?></li>

                            <?php endforeach; ?>

                        </ul>

                    </div>

                <?php endif; ?>


                <!-- CONTACT FORM -->

                <form action="contact.php" method="POST" class="contact-form">

                    <!-- CSRF TOKEN -->

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e(csrfToken()) ?>"
                    >


                    <!-- HONEYPOT SPAM PROTECTION -->

                    <div class="contact-honeypot" aria-hidden="true">

                        <input
                            type="text"
                            name="contact_middle_name"
                            tabindex="-1"
                            autocomplete="new-password"
                        >

                    </div>


                    <!-- FULL NAME -->

                    <div class="contact-form-group">

                        <label for="contact-name">Full Name</label>

                        <input
                            type="text"
                            id="contact-name"
                            name="name"
                            placeholder="Enter your full name"
                            value="<?= e($old['name']) ?>"
                            maxlength="150"
                            autocomplete="name"
                            required
                        >

                    </div>


                    <!-- EMAIL ADDRESS -->

                    <div class="contact-form-group">

                        <label for="contact-email">Email Address</label>

                        <input
                            type="email"
                            id="contact-email"
                            name="email"
                            placeholder="Enter your email address"
                            value="<?= e($old['email']) ?>"
                            maxlength="190"
                            autocomplete="email"
                            required
                        >

                    </div>


                    <!-- SUBJECT -->

                    <div class="contact-form-group">

                        <label for="contact-subject">Subject</label>

                        <input
                            type="text"
                            id="contact-subject"
                            name="subject"
                            placeholder="What is your enquiry about?"
                            value="<?= e($old['subject']) ?>"
                            maxlength="255"
                            required
                        >

                    </div>


                    <!-- MESSAGE -->

                    <div class="contact-form-group">

                        <label for="contact-message">Your Message</label>

                        <textarea
                            id="contact-message"
                            name="message"
                            rows="7"
                            maxlength="10000"
                            placeholder="Write your message here..."
                            required
                        ><?= e($old['message']) ?></textarea>

                    </div>


                    <!-- SUBMIT BUTTON -->

                    <button type="submit" class="contact-submit-button">
                        Send Message →
                    </button>

                </form>

            </div>


            <!-- CONTACT INFORMATION -->

            <aside class="contact-information">

                <span class="contact-kicker">CONTACT DSPARROT</span>

                <h2>Let's Start a Conversation.</h2>

                <p>
                    We welcome feedback, story suggestions, corrections
                    and professional enquiries from our readers.
                </p>


                <!-- GENERAL ENQUIRIES -->

                <div class="contact-info-item">

                    <span class="contact-info-number">01</span>

                    <div>

                        <h3>General Enquiries</h3>

                        <p>
                            Questions about our publication,
                            stories or website.
                        </p>

                    </div>

                </div>


                <!-- EDITORIAL FEEDBACK -->

                <div class="contact-info-item">

                    <span class="contact-info-number">02</span>

                    <div>

                        <h3>Editorial Feedback</h3>

                        <p>
                            Share story suggestions, corrections
                            and feedback with our team.
                        </p>

                    </div>

                </div>


                <!-- BUSINESS AND ADVERTISING -->

                <div class="contact-info-item">

                    <span class="contact-info-number">03</span>

                    <div>

                        <h3>Business & Advertising</h3>

                        <p>
                            Contact us about partnerships,
                            advertising and business opportunities.
                        </p>

                    </div>

                </div>


                <!-- CONTACT NOTE -->

                <div class="contact-info-note">

                    <strong>We value your voice.</strong>

                    <p>
                        Every message submitted through this page
                        is stored for our team to review.
                    </p>

                </div>

            </aside>

        </section>

    </div>

</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

<script src="assets/js/main.js"></script>

</body>
</html>
