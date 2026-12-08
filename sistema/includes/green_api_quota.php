<?php
declare(strict_types=1);

// Keep only quota metadata. Provider descriptions can contain private identifiers or URLs.
function ga_quota_record(PDO $db, array $body, array $cfg): bool {
    if (($body['typeWebhook'] ?? '') !== 'quotaExceeded' ||
        (string)($body['instanceData']['idInstance'] ?? '') !== $cfg['instance_id']) return false;
    $q = $body['quotaData'] ?? null;
    if (!is_array($q) || ($q['method'] ?? '') !== 'correspondents') return false;
    $used = filter_var($q['used'] ?? null, FILTER_VALIDATE_INT);
    $total = filter_var($q['total'] ?? null, FILTER_VALIDATE_INT);
    if ($used === false || $total === false || $used < 0 || $total < 1 || $total > 100000) return false;
    $description = is_string($q['description'] ?? null) ? substr($q['description'], 0, 8192) : '';
    preg_match_all('/\b\d{5,30}(?:-\d{5,20})?@(?:g\.us|c\.us|s\.whatsapp\.net|lid)\b/', $description, $matches);
    $chats = array_values(array_unique(array_slice($matches[0], 0, 100)));
    ga_runtime($db, 'chat_quota', [
        'instance' => $cfg['instance_id'], 'updated' => time(), 'used' => $used,
        'total' => $total, 'allowed_chats' => $chats, 'received_after' => [],
    ]);
    return true;
}

function ga_quota_received(PDO $db, array $cfg, string $chat): void {
    $quota = ga_runtime($db, 'chat_quota');
    if (($quota['instance'] ?? '') !== $cfg['instance_id'] || !str_ends_with($chat, '@g.us')) return;
    if (in_array($chat, $quota['allowed_chats'] ?? [], true) || isset($quota['received_after'][$chat])) return;
    $quota['received_after'][$chat] = time();
    ga_runtime($db, 'chat_quota', $quota);
}

function ga_quota_status(PDO $db, array $cfg, array $groups): array {
    $quota = ga_runtime($db, 'chat_quota');
    if (($quota['instance'] ?? '') !== $cfg['instance_id']) return [];
    $blocked = [];
    foreach ($groups as $group) {
        if (empty($group['autorizado']) || (empty($group['captura']) && empty($group['respuestas']))) continue;
        if (!in_array($group['id'], $quota['allowed_chats'] ?? [], true) &&
            !isset($quota['received_after'][$group['id']])) $blocked[] = $group['nombre'];
    }
    $quota['groups_to_verify'] = $blocked;
    return $quota;
}

function ga_quota_chat_label(string $chat, array $groups): string {
    foreach ($groups as $group) if ($group['id'] === $chat) return $group['nombre'];
    if (str_ends_with($chat, '@g.us')) return 'Grupo ' . $chat;
    return 'Chat individual …' . substr(explode('@', $chat)[0], -4);
}
