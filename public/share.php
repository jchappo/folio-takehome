<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/layout.php';

$staff = current_staff();
ensure_document_public_ids();

$docId = (int) ($_GET['doc'] ?? 0);
$stmt = db()->prepare('SELECT * FROM documents WHERE id = ?');
$stmt->execute([$docId]);
$doc = $stmt->fetch();

if (!$doc) {
    http_response_code(404);
    render_header('Not found', $staff);
    ?>
    <div class="banner banner-error">Document not found.</div>
    <p><a href="/admin.php" class="back-link">← back to admin</a></p>
    <?php
    render_footer();
    exit;
}

$error = null;
$created_token = null;
$created_link = null;
$created_availability = null;
$publish_at_input = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $publish_at_input = trim($_POST['publish_at'] ?? '');
    if ($email === '') {
        $error = 'Recipient email is required.';
    } else {
        try {
            $publishAtUtc = parse_chicago_datetime_to_utc($publish_at_input);
            if ($publishAtUtc !== null && $publishAtUtc <= utc_now()) {
                throw new InvalidArgumentException('Publish time must be in the future or left blank for immediate access.');
            }

            $token = random_token();
            $stmt = db()->prepare('
                INSERT INTO shares (document_id, token, recipient_email, publish_at, redeemed_at)
                VALUES (?, ?, ?, ?, NULL)
            ');
            $stmt->execute([$doc['id'], $token, $email, $publishAtUtc]);
            $shareId = (int) db()->lastInsertId();
            audit_log('create', 'share', $shareId, [
                'document_id' => $doc['id'],
                'document_public_id' => $doc['public_id'],
                'recipient_email' => $email,
                'publish_at' => $publishAtUtc,
            ]);
            $created_token = $token;
            $created_link = 'http://' . $_SERVER['HTTP_HOST'] . '/view.php?id=' . rawurlencode($doc['public_id']) . '&token=' . rawurlencode($token);
            $created_availability = $publishAtUtc === null
                ? 'Available immediately.'
                : 'Available ' . format_utc_for_chicago($publishAtUtc) . '.';
            $publish_at_input = '';
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        }
    }
}

render_header('Share · ' . $doc['title'], $staff);
?>

<a href="/admin.php" class="back-link">← back to admin</a>

<h1 class="page-title">Share "<?= h($doc['title']) ?>"</h1>
<p class="page-subtitle">Generate a one-time link for a recipient.</p>

<?php if ($error): ?>
    <div class="banner banner-error"><?= h($error) ?></div>
<?php endif ?>

<?php if ($created_token): ?>
    <div class="banner banner-success">
        Share link ready:
        <code><?= h($created_link) ?></code>
        <div><?= h($created_availability) ?></div>
    </div>
<?php endif ?>

<section class="card">
    <h2 class="card-title">Create share link</h2>
    <form method="post">
        <div class="form-field">
            <label for="email">Recipient email</label>
            <input type="email" id="email" name="email" required>
        </div>
        <div class="form-field">
            <label for="publish_at">Publish time (America/Chicago)</label>
            <input type="datetime-local" id="publish_at" name="publish_at" value="<?= h($publish_at_input) ?>">
        </div>
        <button type="submit" class="btn">Generate link</button>
    </form>
</section>

<?php render_footer(); ?>
