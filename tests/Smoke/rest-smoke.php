<?php

/**
 * End-to-end smoke test of the REST API on a real install, run with:
 *   wp eval-file rest-smoke.php <admin-user-id>
 *
 * Everything runs inside one database transaction that is rolled back at the end,
 * so the CRM is left exactly as it was: no test records, timeline entries or audit rows remain.
 */

// No strict_types: wp eval-file runs this through eval(), where the declaration is not allowed.

global $wpdb;

$userId = (int) ($args[0] ?? 1);
wp_set_current_user($userId);
if (!current_user_can('ccrm_access')) {
    WP_CLI::error('That user has no CRM access.');
}

$failures = 0;
$check = static function (string $label, bool $ok, mixed $detail = null) use (&$failures): void {
    if ($ok) {
        WP_CLI::log("ok   {$label}");
        return;
    }
    $failures++;
    WP_CLI::warning("FAIL {$label}" . ($detail !== null ? ': ' . wp_json_encode($detail) : ''));
};
$call = static function (string $method, string $route, array $body = []): WP_REST_Response {
    $request = new WP_REST_Request($method, '/chick-crm/v1' . $route);
    if ($method === 'GET') {
        $request->set_query_params($body);
    } elseif ($body !== []) {
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode($body));
    }
    return rest_get_server()->dispatch($request);
};

$wpdb->query('START TRANSACTION');
try {
    $r = $call('POST', '/clients', ['display_name' => 'Smoke Test Inc', 'default_currency' => 'CAD']);
    $check('create client', $r->get_status() === 201, $r->get_data());
    $client = $r->get_data();

    $r = $call('POST', '/contacts', ['first_name' => 'Ada', 'email' => 'ADA@EXAMPLE.COM', 'client_id' => $client['id'], 'is_primary' => true]);
    $check('create linked contact', $r->get_status() === 201 && $r->get_data()['email'] === 'ada@example.com', $r->get_data());
    $contact = $r->get_data();

    $r = $call('POST', '/contacts', ['first_name' => 'No', 'consent_email' => true]);
    $check('consent without a source is refused', $r->get_status() === 422, $r->get_data());

    $r = $call('GET', '/clients/' . $client['id'] . '/contacts');
    $check('list client contacts', count($r->get_data()) === 1 && $r->get_data()[0]['link']['is_primary'] === true, $r->get_data());

    $pipelines = $call('GET', '/pipelines')->get_data();
    $stages = $pipelines[0]['stages'] ?? [];
    $check('default pipeline has 7 stages', count($stages) === 7, $pipelines);
    $byKey = array_column($stages, null, 'key');

    $r = $call('POST', '/deals', ['client_id' => $client['id'], 'title' => 'New website', 'value' => '4500.50']);
    $deal = $r->get_data();
    $check('create deal in first stage, client currency', $r->get_status() === 201
        && $deal['stage_id'] === $byKey['lead']['id'] && $deal['value']['amount_minor'] === 450050
        && $deal['currency'] === 'CAD', $deal);

    $r = $call('POST', '/deals/' . $deal['id'] . '/move', ['stage_id' => $byKey['proposal_sent']['id']]);
    $check('move deal', $r->get_status() === 200 && $r->get_data()['stage_id'] === $byKey['proposal_sent']['id'], $r->get_data());

    $r = $call('GET', '/clients/' . $client['id']);
    $check('client stage follows the deal', $r->get_data()['lifecycle_stage'] === 'proposal_sent', $r->get_data());

    $r = $call('POST', '/deals/' . $deal['id'] . '/move', ['stage_id' => $byKey['lost']['id'], 'lost_reason' => 'Budget']);
    $check('lose deal with reason', $r->get_data()['lost_reason'] === 'Budget' && $r->get_data()['closed_at'] !== null, $r->get_data());
    $check('client becomes lost', $call('GET', '/clients/' . $client['id'])->get_data()['lifecycle_stage'] === 'lost_archived');

    $r = $call('PATCH', '/deals/' . $deal['id'], ['currency' => 'USD']);
    $check('currency change without new value is refused', $r->get_status() === 422, $r->get_data());

    $r = $call('POST', '/clients/' . $client['id'] . '/timeline', ['kind' => 'call', 'summary' => 'Discussed scope']);
    $check('log a call', $r->get_status() === 201, $r->get_data());
    $r = $call('POST', '/clients/' . $client['id'] . '/timeline', ['kind' => 'email', 'summary' => 'Sent quote']);
    $check('manual email entry is refused', $r->get_status() === 422, $r->get_data());

    $timeline = $call('GET', '/clients/' . $client['id'] . '/timeline')->get_data();
    $kinds = array_column($timeline, 'kind');
    $check('timeline has manual and automatic entries', in_array('call', $kinds, true)
        && in_array('deal_created', $kinds, true) && in_array('deal_stage_changed', $kinds, true)
        && in_array('contact_added', $kinds, true) && in_array('client_created', $kinds, true), $kinds);

    $r = $call('DELETE', '/clients/' . $client['id'] . '/contacts/' . $contact['id']);
    $check('unlink contact', $r->get_status() === 200, $r->get_data());

    $audit = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}ccrm_audit_log WHERE actor_id = %d AND created_at >= %s",
        $userId,
        gmdate('Y-m-d H:i:s', time() - 300)
    ));
    $check('writes were audited', $audit >= 8, $audit);

    wp_set_current_user(0);
    $check('anonymous is refused', $call('GET', '/deals')->get_status() === 401);
} finally {
    $wpdb->query('ROLLBACK');
}

$left = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}ccrm_clients WHERE display_name = %s", 'Smoke Test Inc'));
$check('rollback left nothing behind', $left === 0, $left);

$failures === 0 ? WP_CLI::success('All smoke checks passed.') : WP_CLI::error("{$failures} smoke check(s) failed.");
