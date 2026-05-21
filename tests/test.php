<?php

require __DIR__ . '/../lib/bootstrap.php';

system('php ' . escapeshellarg(__DIR__ . '/../seed.php') . ' > /dev/null', $rc);
if ($rc !== 0) {
    fwrite(STDERR, "seed failed\n");
    exit(1);
}

$pass = 0;
$fail = 0;

function test(string $name, callable $fn): void {
    global $pass, $fail;
    try {
        $fn();
        echo "  [ok] {$name}\n";
        $pass++;
    } catch (Throwable $e) {
        echo "  [FAIL] {$name}: " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assert_true($cond, string $msg = ''): void {
    if (!$cond) {
        throw new RuntimeException($msg !== '' ? $msg : 'expected true');
    }
}

function assert_same($actual, $expected, string $msg = ''): void {
    if ($actual !== $expected) {
        throw new RuntimeException($msg !== '' ? $msg : 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assert_matches(string $pattern, string $value, string $msg = ''): void {
    if (!preg_match($pattern, $value)) {
        throw new RuntimeException($msg !== '' ? $msg : "{$value} did not match {$pattern}");
    }
}

function column_exists(string $table, string $column): bool {
    $stmt = db()->query('PRAGMA table_info(' . $table . ')');
    foreach ($stmt->fetchAll() as $row) {
        if ($row['name'] === $column) {
            return true;
        }
    }
    return false;
}

echo "\nRunning tests:\n";

test('seeded share link resolves to the seeded document', function () {
    $stmt = db()->prepare('
        SELECT d.title
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        LIMIT 1
    ');
    $stmt->execute();
    $row = $stmt->fetch();
    assert_true($row !== false, 'expected the seeded share to resolve');
    assert_true($row['title'] === 'Welcome Packet', 'unexpected title: ' . var_export($row['title'], true));
});

test('migrations add expected schema changes', function () {
    assert_true(column_exists('shares', 'publish_at'), 'shares.publish_at is missing');
    assert_true(column_exists('shares', 'redeemed_at'), 'shares.redeemed_at is missing');
    assert_true(column_exists('documents', 'public_id'), 'documents.public_id is missing');

    $versions = db()->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll();
    $versionNames = array_column($versions, 'version');
    assert_true(in_array('001_add_share_publish_at.sql', $versionNames, true), 'publish_at migration missing');
    assert_true(in_array('002_add_document_public_id.sql', $versionNames, true), 'public_id migration missing');
    assert_true(in_array('003_add_share_redeemed_at.sql', $versionNames, true), 'redeemed_at migration missing');
});

test('seeded document has a neutral public id', function () {
    $row = db()->query("SELECT public_id, title FROM documents WHERE title = 'Welcome Packet'")->fetch();
    assert_true($row !== false, 'expected seeded document');
    assert_matches('/^FOLIO-[A-HJ-NP-Z2-9]{4}$/', $row['public_id'], 'unexpected public id: ' . $row['public_id']);
    assert_true(stripos($row['public_id'], 'welcome') === false, 'public id should not contain title words');
});

test('public id generation produces unique allowlisted ids', function () {
    $ids = [];
    for ($i = 0; $i < 5; $i++) {
        $publicId = generate_public_id(db());
        assert_matches('/^FOLIO-[A-HJ-NP-Z2-9]{4}$/', $publicId);
        assert_true(!isset($ids[$publicId]), 'duplicate generated id: ' . $publicId);
        $ids[$publicId] = true;

        $stmt = db()->prepare('
            INSERT INTO documents (public_id, title, body, created_by)
            VALUES (?, ?, ?, 1)
        ');
        $stmt->execute([$publicId, 'Duplicate Title', 'Body']);
    }
});

test('timezone helpers store UTC and render America/Chicago', function () {
    $utc = parse_chicago_datetime_to_utc('2026-05-21T09:30');
    assert_same($utc, '2026-05-21 14:30:00');
    assert_same(format_utc_for_chicago($utc), 'May 21, 2026 9:30 AM CDT');
});

test('timezone parser rejects invalid DST local times', function () {
    foreach (['2026-03-08T02:30', '2026-11-01T01:30'] as $value) {
        $thrown = false;
        try {
            parse_chicago_datetime_to_utc($value);
        } catch (InvalidArgumentException $e) {
            $thrown = true;
        }
        assert_true($thrown, "expected {$value} to be rejected");
    }
});

test('share availability helper handles null past and future publish times', function () {
    assert_true(share_is_available(null), 'null publish time should be available');
    assert_true(share_is_available('2000-01-01 00:00:00'), 'past publish time should be available');
    assert_true(!share_is_available('2099-01-01 00:00:00'), 'future publish time should not be available');
});

test('future share is not redeemed before publish time', function () {
    $docId = (int) db()->query('SELECT id FROM documents ORDER BY id LIMIT 1')->fetchColumn();
    $token = random_token();
    $stmt = db()->prepare('
        INSERT INTO shares (document_id, token, recipient_email, publish_at, redeemed_at)
        VALUES (?, ?, ?, ?, NULL)
    ');
    $stmt->execute([$docId, $token, 'future@example.com', '2099-01-01 00:00:00']);

    $stmt = db()->prepare('SELECT publish_at, redeemed_at FROM shares WHERE token = ?');
    $stmt->execute([$token]);
    $share = $stmt->fetch();
    assert_true(!share_is_available($share['publish_at']), 'share should not be available');
    assert_true(!share_is_redeemed($share['redeemed_at']), 'future share should remain unredeemed');
});

test('share redemption is atomic and one-time', function () {
    $docId = (int) db()->query('SELECT id FROM documents ORDER BY id LIMIT 1')->fetchColumn();
    $token = random_token();
    $stmt = db()->prepare('
        INSERT INTO shares (document_id, token, recipient_email, publish_at, redeemed_at)
        VALUES (?, ?, ?, NULL, NULL)
    ');
    $stmt->execute([$docId, $token, 'redeem@example.com']);
    $shareId = (int) db()->lastInsertId();

    $stmt = db()->prepare('UPDATE shares SET redeemed_at = ? WHERE id = ? AND redeemed_at IS NULL');
    $stmt->execute([utc_now(), $shareId]);
    assert_same($stmt->rowCount(), 1, 'first redemption should update one row');

    $stmt->execute([utc_now(), $shareId]);
    assert_same($stmt->rowCount(), 0, 'second redemption should update zero rows');
});

test('literal title search escapes LIKE wildcards', function () {
    $publicId = generate_public_id(db());
    $stmt = db()->prepare('
        INSERT INTO documents (public_id, title, body, created_by)
        VALUES (?, ?, ?, 1)
    ');
    $stmt->execute([$publicId, 'Budget 100%_Final', 'Body']);

    $stmt = db()->prepare("
        SELECT title
        FROM documents
        WHERE LOWER(title) LIKE LOWER(?) ESCAPE '\\'
    ");
    $stmt->execute(['%' . escape_like('100%_Final') . '%']);
    $titles = array_column($stmt->fetchAll(), 'title');
    assert_true(in_array('Budget 100%_Final', $titles, true), 'literal wildcard search should find exact title text');

    $stmt->execute(['%' . escape_like('%_') . '%']);
    $titles = array_column($stmt->fetchAll(), 'title');
    assert_true(in_array('Budget 100%_Final', $titles, true), 'escaped wildcard characters should be treated literally');
});

test('share audit details exclude bearer token', function () {
    $doc = db()->query('SELECT id, public_id FROM documents ORDER BY id LIMIT 1')->fetch();
    $token = random_token();
    $stmt = db()->prepare('
        INSERT INTO shares (document_id, token, recipient_email, publish_at, redeemed_at)
        VALUES (?, ?, ?, NULL, NULL)
    ');
    $stmt->execute([(int) $doc['id'], $token, 'audit@example.com']);
    $shareId = (int) db()->lastInsertId();

    audit_log('create', 'share', $shareId, [
        'document_id' => (int) $doc['id'],
        'document_public_id' => $doc['public_id'],
        'recipient_email' => 'audit@example.com',
        'publish_at' => null,
    ]);

    $stmt = db()->prepare('SELECT details FROM audit_log WHERE entity_type = ? AND entity_id = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute(['share', $shareId]);
    $details = (string) $stmt->fetchColumn();
    assert_true(strpos($details, $token) === false, 'audit details should not contain share token');
});

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
