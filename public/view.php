<?php

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/layout.php';

function render_share_unavailable(int $status, string $title, string $message): void {
    http_response_code($status);
    render_header($title);
    ?>
    <div class="centered-message">
        <h1><?= h($title) ?></h1>
        <p><?= h($message) ?></p>
    </div>
    <?php
    render_footer();
    exit;
}

$token = $_GET['token'] ?? '';
$publicId = trim($_GET['id'] ?? '');

$stmt = db()->prepare('
    SELECT
        s.id AS share_id,
        s.recipient_email,
        s.publish_at,
        s.redeemed_at,
        d.id AS document_id,
        d.public_id,
        d.title,
        d.body
    FROM shares s
    JOIN documents d ON d.id = s.document_id
    WHERE s.token = ?
');
$stmt->execute([$token]);
$doc = $stmt->fetch();

if (!$doc) {
    render_share_unavailable(404, 'Share link not found', 'The link you used is invalid or has been removed.');
}

if ($publicId !== '' && !hash_equals((string) $doc['public_id'], $publicId)) {
    render_share_unavailable(404, 'Share link not found', 'The link you used is invalid or has been removed.');
}

if (!share_is_available($doc['publish_at'])) {
    $availableAt = format_utc_for_chicago($doc['publish_at']);
    render_share_unavailable(
        403,
        'Document not available yet',
        'This document will be available on ' . $availableAt . '.'
    );
}

if (share_is_redeemed($doc['redeemed_at'])) {
    render_share_unavailable(404, 'Share link unavailable', 'The link you used is invalid or has expired.');
}

$stmt = db()->prepare('
    UPDATE shares
    SET redeemed_at = ?
    WHERE id = ? AND redeemed_at IS NULL
');
$stmt->execute([utc_now(), (int) $doc['share_id']]);
if ($stmt->rowCount() !== 1) {
    render_share_unavailable(404, 'Share link unavailable', 'The link you used is invalid or has expired.');
}

render_header($doc['title']);
?>

<h1 class="page-title"><?= h($doc['title']) ?></h1>
<p class="meta">Shared with <?= h($doc['recipient_email']) ?></p>

<pre class="doc-body"><?= h($doc['body']) ?></pre>

<?php render_footer(); ?>
