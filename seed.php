<?php

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/migrations.php';

$dbPath = __DIR__ . '/db.sqlite';
if (file_exists($dbPath)) {
    unlink($dbPath);
}

$pdo = db();
$pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));
run_migrations($pdo, __DIR__ . '/migrations');

$pdo->exec("
    INSERT INTO staff (email, name) VALUES
        ('freddy@folio.example', 'Freddy Folio')
");

$stmt = $pdo->prepare('
    INSERT INTO documents (public_id, title, body, created_by)
    VALUES (?, ?, ?, 1)
');
$stmt->execute([
    generate_public_id($pdo),
    'Welcome Packet',
    "Welcome to Folio!\n\nThis is the body of your welcome packet.",
]);
$docId = (int) $pdo->lastInsertId();
$stmt = $pdo->prepare('SELECT public_id FROM documents WHERE id = ?');
$stmt->execute([$docId]);
$publicId = (string) $stmt->fetchColumn();

$token = random_token();
$stmt = $pdo->prepare('
    INSERT INTO shares (document_id, token, recipient_email, publish_at, redeemed_at)
    VALUES (?, ?, ?, NULL, NULL)
');
$stmt->execute([$docId, $token, 'recipient@example.com']);

echo "Seeded db.sqlite.\n";
echo "Admin:        http://localhost:8000/admin.php\n";
echo "Sample share: http://localhost:8000/view.php?id={$publicId}&token={$token}\n";
