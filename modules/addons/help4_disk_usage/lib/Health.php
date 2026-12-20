<?php
if (!defined('WHMCS')) { exit; }

function help4_disk_usage_has_counts($state)
{
    foreach (['account_count', 'bad_count', 'check_count'] as $field) {
        $value = $state->$field ?? null;
        if ((!is_int($value) && !is_string($value)) || !preg_match('/\A[0-9]{1,10}\z/', (string)$value)) {
            return false;
        }
    }
    return (int)$state->bad_count + (int)$state->check_count <= (int)$state->account_count;
}

function help4_disk_usage_cached_counts($state, $findings)
{
    if (empty($state->last_scan_at) || !help4_disk_usage_has_counts($state)) {
        return 'Unknown';
    }
    return $findings ? (int)$state->bad_count . ' bad / ' . (int)$state->check_count . ' check'
        : (int)$state->account_count . ' tracked accounts';
}

function help4_disk_usage_server_health($server, $state)
{
    if ((int)($server->disabled ?? 0) === 1) {
        return ['status' => 'disabled', 'next_step' => 'Server is disabled in WHMCS.', 'scan_age' => 'disabled', 'sort' => 90];
    }
    if (!$state) {
        return ['status' => 'not_checked', 'next_step' => 'Run Check, then Deploy if the plugin is missing.', 'scan_age' => 'never', 'sort' => 50];
    }
    if (($state->status ?? '') === 'error' || (string)($state->last_error ?? '') !== '') {
        return ['status' => 'error', 'next_step' => 'Review the last error, then run Check after fixing access or server state.', 'scan_age' => help4_disk_usage_age($state->last_scan_at ?? null), 'sort' => 10];
    }
    if (($state->status ?? '') === 'update_available') {
        return ['status' => 'update_available', 'next_step' => 'Run Update to pull the configured release tarball.', 'scan_age' => help4_disk_usage_age($state->last_scan_at ?? null), 'sort' => 25];
    }
    if (($state->status ?? '') === 'partial') {
        return ['status' => 'attention', 'next_step' => 'Check scan limits and errors; full coverage was not confirmed.', 'scan_age' => help4_disk_usage_age($state->last_scan_at ?? null), 'sort' => 28];
    }
    if (($state->status ?? '') === 'not_installed') {
        return ['status' => 'not_synced', 'next_step' => 'Verify plugin installation before syncing.', 'scan_age' => 'unavailable', 'sort' => 40];
    }

    // Check, Update and Deploy can leave an older scan timestamp in the same database row.
    $needsSync = ['status' => 'not_synced', 'next_step' => 'Run Sync to confirm current coverage.', 'scan_age' => 'unknown', 'sort' => 40];
    $last = $state->last_scan_at ?? null;
    $timestamp = is_string($last) ? strtotime($last) : false;
    if (($state->status ?? '') !== 'synced' || !$timestamp || date('Y-m-d H:i:s', $timestamp) !== $last || $timestamp > time()) {
        return $needsSync;
    }
    $ageSeconds = time() - $timestamp;
    if ($ageSeconds > 86400) {
        return ['status' => 'stale', 'next_step' => 'Run Sync; last scan is older than 24 hours.', 'scan_age' => help4_disk_usage_age($state->last_scan_at), 'sort' => 20];
    }
    $summary = is_string($state->raw_summary ?? null) ? json_decode($state->raw_summary, true) : null;
    if (!help4_disk_usage_has_counts($state) || ($summary['scan_complete'] ?? null) !== true
        || ($summary['scope_complete'] ?? null) !== true || ($summary['accounts_remaining'] ?? null) !== 0
        || ($summary['generated_at'] ?? null) !== gmdate('Y-m-d\TH:i:s\Z', $timestamp)
        || ($summary['scope_account_count'] ?? null) !== (int)$state->account_count
        || ($summary['batch_account_count'] ?? null) !== (int)$state->account_count) {
        return $needsSync;
    }
    if ((int)$state->bad_count > 0 || (int)$state->check_count > 0) {
        return ['status' => 'attention', 'next_step' => 'Review Customer Reports for bad/check accounts.', 'scan_age' => help4_disk_usage_age($state->last_scan_at), 'sort' => 30];
    }
    return ['status' => 'healthy', 'next_step' => 'No immediate action needed.', 'scan_age' => help4_disk_usage_age($state->last_scan_at), 'sort' => 80];
}

function help4_disk_usage_health_counts($rows)
{
    $counts = ['healthy' => 0, 'attention' => 0, 'stale' => 0, 'error' => 0, 'not_checked' => 0, 'not_synced' => 0, 'update_available' => 0, 'disabled' => 0];
    foreach ($rows as $row) {
        $key = $row['health'];
        if (!isset($counts[$key])) {
            $counts[$key] = 0;
        }
        $counts[$key]++;
    }
    return $counts;
}

function help4_disk_usage_age($datetime)
{
    if (!$datetime) {
        return 'never';
    }
    $ts = strtotime((string)$datetime);
    if (!$ts) {
        return 'unknown age';
    }
    $seconds = max(0, time() - $ts);
    if ($seconds < 3600) {
        return floor($seconds / 60) . ' minutes ago';
    }
    if ($seconds < 86400) {
        return floor($seconds / 3600) . ' hours ago';
    }
    return floor($seconds / 86400) . ' days ago';
}
