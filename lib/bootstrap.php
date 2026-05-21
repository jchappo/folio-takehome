<?php

date_default_timezone_set('America/Chicago');

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $path = __DIR__ . '/../db.sqlite';
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
    return $pdo;
}

function current_staff(): array {
    $stmt = db()->prepare('SELECT * FROM staff WHERE id = 1');
    $stmt->execute();
    $row = $stmt->fetch();
    if (!$row) {
        throw new RuntimeException('No staff row #1 found. Did you run `php seed.php`?');
    }
    return $row;
}

function audit_log(string $action, string $entity_type, int $entity_id, array $details = []): void {
    $staff = current_staff();
    $stmt = db()->prepare('
        INSERT INTO audit_log (staff_id, action, entity_type, entity_id, details)
        VALUES (?, ?, ?, ?, ?)
    ');
    $stmt->execute([
        $staff['id'],
        $action,
        $entity_type,
        $entity_id,
        json_encode($details),
    ]);
}

function random_token(int $bytes = 16): string {
    return bin2hex(random_bytes($bytes));
}

function chicago_timezone(): DateTimeZone {
    return new DateTimeZone('America/Chicago');
}

function utc_timezone(): DateTimeZone {
    return new DateTimeZone('UTC');
}

function utc_now(): string {
    return (new DateTimeImmutable('now', utc_timezone()))->format('Y-m-d H:i:s');
}

function parse_chicago_datetime_to_utc(?string $value): ?string {
    $value = trim($value ?? '');
    if ($value === '') {
        return null;
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value)) {
        throw new InvalidArgumentException('Publish time is invalid.');
    }

    if (chicago_wall_time_is_transition_gap_or_overlap($value)) {
        throw new InvalidArgumentException('Publish time is ambiguous because of daylight saving time.');
    }

    $local = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, chicago_timezone());
    $errors = DateTimeImmutable::getLastErrors();
    if (
        $local === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $local->format('Y-m-d\TH:i') !== $value
    ) {
        throw new InvalidArgumentException('Publish time is invalid.');
    }

    return $local->setTimezone(utc_timezone())->format('Y-m-d H:i:s');
}

function chicago_wall_time_is_transition_gap_or_overlap(string $value): bool {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/', $value, $matches)) {
        return true;
    }

    $wall = gmmktime(
        (int) $matches[4],
        (int) $matches[5],
        0,
        (int) $matches[2],
        (int) $matches[3],
        (int) $matches[1]
    );
    if ($wall === false) {
        return true;
    }

    $transitions = chicago_timezone()->getTransitions($wall - 172800, $wall + 172800);
    if ($transitions === false) {
        return true;
    }

    for ($i = 1, $count = count($transitions); $i < $count; $i++) {
        $previousOffset = (int) $transitions[$i - 1]['offset'];
        $nextOffset = (int) $transitions[$i]['offset'];
        if ($previousOffset === $nextOffset) {
            continue;
        }

        $start = $transitions[$i]['ts'] + min($previousOffset, $nextOffset);
        $end = $transitions[$i]['ts'] + max($previousOffset, $nextOffset);
        if ($wall >= $start && $wall < $end) {
            return true;
        }
    }

    return false;
}

function format_utc_for_chicago(?string $value): ?string {
    $value = trim($value ?? '');
    if ($value === '') {
        return null;
    }

    $utc = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, utc_timezone());
    if ($utc === false) {
        return null;
    }

    return $utc->setTimezone(chicago_timezone())->format('M j, Y g:i A T');
}

function share_is_available(?string $publishAtUtc): bool {
    return $publishAtUtc === null || $publishAtUtc === '' || $publishAtUtc <= utc_now();
}

function share_is_redeemed(?string $redeemedAtUtc): bool {
    return $redeemedAtUtc !== null && $redeemedAtUtc !== '';
}

function generate_public_id(PDO $db): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $length = strlen($alphabet);
    $stmt = $db->prepare('SELECT 1 FROM documents WHERE public_id = ?');

    for ($attempt = 0; $attempt < 100; $attempt++) {
        $code = '';
        for ($i = 0; $i < 4; $i++) {
            $code .= $alphabet[random_int(0, $length - 1)];
        }

        $publicId = 'FOLIO-' . $code;
        $stmt->execute([$publicId]);
        if (!$stmt->fetchColumn()) {
            return $publicId;
        }
    }

    throw new RuntimeException('Unable to generate a unique document ID.');
}

function ensure_document_public_ids(): void {
    $stmt = db()->query("
        SELECT id
        FROM documents
        WHERE public_id IS NULL OR public_id = ''
        ORDER BY id ASC
    ");
    $update = db()->prepare('UPDATE documents SET public_id = ? WHERE id = ?');

    foreach ($stmt->fetchAll() as $row) {
        $update->execute([generate_public_id(db()), (int) $row['id']]);
    }
}

function escape_like(string $value): string {
    return strtr($value, [
        '\\' => '\\\\',
        '%' => '\\%',
        '_' => '\\_',
    ]);
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
