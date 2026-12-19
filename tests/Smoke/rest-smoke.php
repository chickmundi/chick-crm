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

// Never touch the two-step login of a user who really uses it.
$had2fa = (new \ChickCRM\Security\TwoFactor())->isEnabled($userId);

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

    // Projects and tasks
    $r = $call('POST', '/deals', ['client_id' => $client['id'], 'title' => 'Website build', 'value' => '3000']);
    $deal2 = $r->get_data();
    $types = array_column($call('GET', '/project-types')->get_data(), null, 'key');
    $check('four project types are seeded', count($types) === 4 && isset($types['business_website']), array_keys($types));
    $template = $types['business_website']['template'];

    $r = $call('POST', '/projects', ['deal_id' => $deal2['id'], 'type_id' => $types['business_website']['id'], 'start_date' => '2027-01-04']);
    $project = $r->get_data();
    $check('start project from a deal', $r->get_status() === 201 && $project['client_id'] === $client['id']
        && $project['name'] === 'Website build' && $project['budget']['amount_minor'] === 300000
        && count($project['stages']) === count($template['stages']), $project);

    $tasks = $call('GET', '/projects/' . $project['id'] . '/tasks')->get_data();
    $first = $tasks[0] ?? [];
    $check('template tasks are created, dated and assigned', count($tasks) === count($template['tasks'])
        && $first['due_date'] === gmdate('Y-m-d', strtotime('2027-01-04 +' . $template['tasks'][0]['offset_days'] . ' days'))
        && $first['assignee_id'] === $userId, $first);
    $check('client stage becomes active project', $call('GET', '/clients/' . $client['id'])->get_data()['lifecycle_stage'] === 'active_project');

    $r = $call('POST', '/tasks/' . $first['id'] . '/move', ['status' => 'done']);
    $check('complete a task', $r->get_status() === 200 && $r->get_data()['completed_at'] !== null, $r->get_data());
    $check('project progress updates', $call('GET', '/projects/' . $project['id'])->get_data()['progress_pct'] > 0);

    $r = $call('POST', '/tasks', ['project_id' => $project['id'], 'title' => 'Collect logo files', 'due_date' => '2027-01-05', 'assignee_id' => $userId]);
    $check('add a task', $r->get_status() === 201, $r->get_data());
    $r = $call('POST', '/tasks', ['project_id' => $project['id'], 'title' => 'Bad assignee', 'assignee_id' => 999999]);
    $check('assignee without CRM access is refused', $r->get_status() === 422, $r->get_data());
    $r = $call('PATCH', '/projects/' . $project['id'], ['due_date' => '2026-01-01']);
    $check('due date before start is refused', $r->get_status() === 422, $r->get_data());

    $today = $call('GET', '/today', ['date' => '2027-01-05'])->get_data();
    $todayTitles = array_column($today['today'], 'title');
    $check('today view lists my tasks due today', in_array('Collect logo files', $todayTitles, true), $todayTitles);

    $projectKinds = array_column($call('GET', '/projects/' . $project['id'] . '/timeline')->get_data(), 'kind');
    $check('project timeline records creation and done tasks', in_array('project_created', $projectKinds, true)
        && in_array('task_done', $projectKinds, true), $projectKinds);

    // Research
    $r = $call('POST', '/research/runs', ['business_name' => 'Smoke Research Co', 'location' => 'Montreal, QC']);
    $run = $r->get_data();
    $rc = $call('GET', '/clients/' . ($run['client_id'] ?? ''))->get_data();
    $check('start research creates a client at "researching"', $r->get_status() === 201 && $run['status'] === 'identifying'
        && ($rc['lifecycle_stage'] ?? '') === 'researching' && str_contains($run['prompt'], 'Smoke Research Co, Montreal, QC'), $run['status'] ?? $r->get_data());
    $answer = wp_json_encode(['candidates' => [
        ['name' => 'Smoke Research Co (Montreal)', 'website_url' => 'https://smoke-research.example', 'address' => '1 Rue A'],
        ['name' => 'Smoke Research Co (Laval)', 'website_url' => 'https://smoke-laval.example'],
    ]]);
    $r = $call('POST', '/research/runs/' . $run['id'] . '/import', ['answer' => $answer]);
    $check('several matches wait for a pick', $r->get_status() === 200 && $r->get_data()['candidates'] === 2 && $r->get_data()['run']['status'] === 'needs_pick', $r->get_data());
    $cands = array_column($r->get_data()['run']['candidates'], null, 'name');
    $r = $call('POST', '/research/runs/' . $run['id'] . '/pick', ['candidate_id' => $cands['Smoke Research Co (Montreal)']['id']]);
    $check('pick the business', $r->get_data()['status'] === 'researching' && $r->get_data()['website_url'] === 'https://smoke-research.example', $r->get_data());
    $answer = "```json\n" . wp_json_encode([
        'facts' => [
            ['field' => 'contact.phone', 'value' => '+1 514 555 0199', 'source_url' => 'https://smoke-research.example/contact', 'evidence' => 'Call +1 514 555 0199'],
            ['field' => 'business.services', 'value' => 'Roofing', 'source_url' => 'https://directory.example/smoke', 'evidence' => 'Roofing experts'],
            ['field' => 'business.audience', 'value' => 'Homeowners', 'inferred' => true],
            ['field' => 'social.facebook', 'value' => 'https://facebook.com/smoke', 'inferred' => true],
            ['field' => 'location.country', 'value' => 'ca', 'source_url' => 'https://smoke-research.example/contact', 'evidence' => 'Montreal, Canada'],
        ],
        'competitors' => [['name' => 'Rival Roofing', 'website_url' => 'https://rival.example']],
    ]) . "\n```";
    $r = $call('POST', '/research/runs/' . $run['id'] . '/import', ['answer' => $answer]);
    $sum = $r->get_data();
    $check('import facts, skip the guessed social profile', $sum['facts_added'] === 4 && $sum['competitors_added'] === 1 && count($sum['skipped']) === 1 && $sum['run']['status'] === 'review', $sum);
    $again = $call('POST', '/research/runs/' . $run['id'] . '/import', ['answer' => $answer])->get_data();
    $check('re-import does not duplicate', $again['facts_added'] === 0 && $again['duplicates'] === 4, $again);
    $facts = array_column($call('GET', '/clients/' . $run['client_id'] . '/facts', ['status' => 'review'])->get_data(), null, 'field_key');
    $check('confidence set by rules', $facts['contact.phone']['confidence'] === 'high' && $facts['business.services']['confidence'] === 'medium'
        && $facts['business.audience']['status'] === 'ai_assumption' && $facts['business.audience']['confidence'] === 'low', array_map(static fn ($f) => [$f['confidence'], $f['status']], $facts));
    $r = $call('POST', '/facts/accept', ['ids' => [$facts['contact.phone']['id'], $facts['location.country']['id']]]);
    $rc = $call('GET', '/clients/' . $run['client_id'])->get_data();
    $check('accepting facts fills the client record', $r->get_data()['accepted'] === 2 && $rc['phone'] === '+1 514 555 0199' && $rc['country'] === 'CA', [$r->get_data(), $rc['phone'], $rc['country']]);
    $r = $call('POST', '/facts/' . $facts['business.services']['id'] . '/correct', ['value' => 'Roofing and siding']);
    $check('a correction becomes a verified fact by the user', $r->get_data()['status'] === 'verified' && $r->get_data()['source_type'] === 'user', $r->get_data());
    $r = $call('POST', '/facts/' . $facts['business.audience']['id'] . '/reject');
    $check('reject an assumption', $r->get_data()['status'] === 'rejected');
    $r = $call('POST', '/facts', ['subject_id' => $run['client_id'], 'field_key' => 'contact.phone', 'value' => '+1 514 555 0111']);
    $verifiedPhones = array_filter($call('GET', '/clients/' . $run['client_id'] . '/facts', ['status' => 'verified'])->get_data(), static fn ($f) => $f['field_key'] === 'contact.phone');
    $check('a newer accepted phone replaces the old one', $r->get_status() === 201 && count($verifiedPhones) === 1
        && $call('GET', '/clients/' . $run['client_id'])->get_data()['phone'] === '+1 514 555 0111', count($verifiedPhones));
    $comp = $call('GET', '/clients/' . $run['client_id'] . '/competitors')->get_data();
    $r = $call('PATCH', '/competitors/' . $comp[0]['id'], ['status' => 'accepted']);
    $check('keep a competitor', $r->get_data()['status'] === 'accepted');
    $check('research run is complete-able', $call('PATCH', '/research/runs/' . $run['id'], ['status' => 'completed'])->get_data()['status'] === 'completed');
    $check('closed research refuses imports', $call('POST', '/research/runs/' . $run['id'] . '/import', ['answer' => $answer])->get_status() === 422);


    // Website reader: read a real public site (chickservice.com) in background-sized steps, run synchronously here.
    $r = $call('POST', '/research/runs', ['business_name' => 'Smoke Website Reader', 'website_url' => 'https://chickservice.com']);
    $wrun = $r->get_data();
    $check('a run with a website queues the reader', $r->get_status() === 201 && \ChickCRM\Website\Crawler::progress($wrun['id']) !== null, $r->get_data());
    $r = $call('POST', '/research/runs/' . $wrun['id'] . '/website/read');
    $check('a second read while one runs is refused', $r->get_status() === 422, $r->get_data());
    $crawler = new \ChickCRM\Website\Crawler();
    for ($i = 0; $i < 12 && \ChickCRM\Website\Crawler::progress($wrun['id']) !== null; $i++) {
        $crawler->tick($wrun['id']);
    }
    $site = $call('GET', '/research/runs/' . $wrun['id'] . '/website')->get_data();
    $pagesRead = (int) ($site['checks']['metrics']['pages_read'] ?? 0);
    $check('the reader read pages and saved checks', $site['crawl']['step']['status'] === 'done' && $pagesRead >= 2 && count($site['pages']) === $pagesRead
        && count($site['checks']['findings']['findings'] ?? []) >= 5, ['step' => $site['crawl']['step'], 'pages' => $pagesRead]);
    WP_CLI::log('     ' . $pagesRead . ' pages, platforms: ' . implode(', ', $site['checks']['findings']['platforms'] ?? []) . ', counts: ' . wp_json_encode($site['checks']['metrics'] ?? null));
    $siteFacts = $call('GET', '/clients/' . $wrun['client_id'] . '/facts', ['run_id' => $wrun['id']])->get_data();
    $check('facts from the site point to a page on it', $siteFacts === [] || array_filter($siteFacts, static fn (array $f): bool => !str_contains((string) $f['source_url'], 'chickservice.com')) === [], count($siteFacts));
    if (\ChickCRM\Website\PageSpeed::keySource() === null) {
        $check('speed step says a key is needed', $site['pagespeed_configured'] === false && $site['speed_step']['status'] === 'skipped', $site['speed_step']);
        $r = $call('PATCH', '/settings/integrations', ['pagespeed_key' => 'not a key']);
        $check('a malformed PageSpeed key is refused', $r->get_status() === 422);
        $fake = 'AIzaSmokeTest' . str_repeat('x', 26);
        $r = $call('PATCH', '/settings/integrations', ['pagespeed_key' => $fake]);
        $stored = (string) get_option('ccrm_pagespeed_key');
        $check('the key is saved encrypted and never sent back', $r->get_status() === 200 && $r->get_data()['pagespeed']['configured'] === true
            && !str_contains(wp_json_encode($r->get_data()), $fake) && $stored !== '' && !str_contains($stored, $fake), $r->get_data());
        $check('the key can be removed', $call('PATCH', '/settings/integrations', ['pagespeed_key' => ''])->get_data()['pagespeed']['configured'] === false);
    }


    if (!\ChickCRM\Research\Places::configured()) {
        $check('Google lookup without a key is refused clearly', $wrun['google_available'] === false
            && $call('POST', '/research/runs/' . $wrun['id'] . '/google')->get_status() === 422);
        $r = $call('PATCH', '/settings/integrations', ['places_key' => 'AIzaSmokePlaces' . str_repeat('y', 24)]);
        $check('a Places key can be saved and is never sent back', $r->get_status() === 200 && $r->get_data()['places']['configured'] === true
            && !str_contains((string) wp_json_encode($r->get_data()), 'AIzaSmokePlaces'));
        $call('PATCH', '/settings/integrations', ['places_key' => '']);
    }


    // Research report: draft, edit, finalize, share, print.
    $rc = $call('POST', '/clients', ['display_name' => 'Smoke Test Inc', 'default_currency' => 'CAD'])->get_data();
    $call('POST', '/facts', ['subject_id' => $rc['id'], 'field_key' => 'business.description', 'value' => 'Smoke bakery <b>since</b> 1998']);
    $r = $call('POST', '/clients/' . $rc['id'] . '/reports', ['language' => 'fr']);
    $rep = $r->get_data();
    $check('report: draft a French version 1', $r->get_status() === 201 && $rep['version'] === 1 && $rep['status'] === 'draft'
        && str_starts_with($rep['title'], 'Rapport de recherche') && count($rep['sections']) === 10, $r->get_data());
    $check('report: verified fact is cited', str_contains($rep['sections'][0]['body'], 'Smoke bakery since 1998 [1]') && count($rep['cited_sources']) === 1, $rep['sections'][0]);
    $r = $call('PATCH', '/reports/' . $rep['id'], ['sections' => [['key' => 'notes', 'body' => "Call <b>x</b> Monday"]]]);
    $notes = array_column($r->get_data()['sections'] ?? [], null, 'key')['notes'] ?? [];
    $check('report: edit strips markup and marks edited', $r->get_status() === 200 && $notes['body'] === 'Call x Monday' && $notes['edited'] === true, $notes);
    $check('report: rebuild keeps edited sections', $call('POST', '/reports/' . $rep['id'] . '/refresh')->get_status() === 200
        && array_column($call('GET', '/reports/' . $rep['id'])->get_data()['sections'], null, 'key')['notes']['body'] === 'Call x Monday');
    $check('report: a draft cannot be shared', $call('POST', '/reports/' . $rep['id'] . '/share')->get_status() === 422);
    $check('report: finalize', $call('POST', '/reports/' . $rep['id'] . '/finalize')->get_data()['status'] === 'final');
    $check('report: final cannot be edited', $call('PATCH', '/reports/' . $rep['id'], ['title' => 'X'])->get_status() === 422);
    $r = $call('POST', '/reports/' . $rep['id'] . '/share');
    $url = (string) ($r->get_data()['share_url'] ?? '');
    $token = substr($url, strrpos($url, '/') + 1);
    $check('report: share link works and only its hash is kept', $r->get_status() === 200 && $r->get_data()['shared'] === true
        && (new \ChickCRM\Reports\ReportService())->forShareToken($token)['id'] === $rep['id']
        && !str_contains((string) wp_json_encode($call('GET', '/reports/' . $rep['id'])->get_data()), $token), $r->get_data());
    $html = \ChickCRM\Reports\ReportPage::render($call('GET', '/reports/' . $rep['id'])->get_data(), false, 'n');
    $check('report: page renders escaped', str_contains($html, 'Smoke bakery since 1998') && !str_contains($html, '<b>') && str_contains($html, 'id="src-1"'));
    $call('DELETE', '/reports/' . $rep['id'] . '/share');
    $check('report: turned-off link stops working', (new \ChickCRM\Reports\ReportService())->forShareToken($token) === null);
    $r = $call('POST', '/reports/' . $rep['id'] . '/copy');
    $check('report: copy makes draft version 2', $r->get_status() === 201 && $r->get_data()['version'] === 2 && $r->get_data()['status'] === 'draft', $r->get_data());
    $check('report: list shows both versions', count($call('GET', '/clients/' . $rc['id'] . '/reports')->get_data()) === 2);

    // Discovery wizard: open questions, private link, client answers into the review queue.
    $dc = $call('POST', '/clients', ['display_name' => 'Smoke Test Inc', 'default_currency' => 'CAD', 'phone' => '+1 819 555 0100'])->get_data();
    $ov = $call('GET', '/clients/' . $dc['id'] . '/discovery')->get_data();
    $keys = array_column($ov['questions'] ?? [], 'key');
    $check('discovery: asks open questions, not what the record has', in_array('contact.email', $keys, true) && !in_array('contact.phone', $keys, true) && in_array('project.goals', $keys, true), $keys);
    $r = $call('POST', '/clients/' . $dc['id'] . '/discovery', ['language' => 'fr', 'keys' => ['contact.email', 'business.services', 'social', 'project.features']]);
    $durl = (string) ($r->get_data()['url'] ?? '');
    $dtoken = substr($durl, strrpos($durl, '/') + 1);
    $check('discovery: link made with the chosen questions', $r->get_status() === 201 && $r->get_data()['question_count'] === 4 && strlen($dtoken) === 48
        && !str_contains((string) wp_json_encode($call('GET', '/clients/' . $dc['id'] . '/discovery')->get_data()), $dtoken), $r->get_data());
    $ds = new \ChickCRM\Discovery\DiscoveryService();
    $form = $ds->forToken($dtoken);
    $html = \ChickCRM\Discovery\FormPage::render($form, 'Smoke Test Inc', null, []);
    $check('discovery: client form renders the 4 questions', substr_count($html, 'class="q"') === 4 && str_contains($html, 'Courriel de l’entreprise'));
    try {
        $ds->submit($form, ['q' => ['contact.email' => 'nope']]);
        $check('discovery: a bad answer is refused', false);
    } catch (\ChickCRM\Core\ValidationException $e) {
        $check('discovery: a bad answer is refused', isset($e->errors['contact.email']), $e->errors);
    }
    $saved = $ds->submit($form, ['q' => ['contact.email' => 'Hello@Smoke.test', 'business.services' => "Bread\nCakes", 'social' => 'instagram.com/smoketest',
        'project.features' => ['Réservation en ligne']], 'other' => ['project.features' => 'Cartes-cadeaux']]);
    $pending = (new \ChickCRM\Research\FactRepository())->forSubject('client', $dc['id'], ['unverified']);
    $wizard = array_filter($pending, static fn (array $f): bool => $f['source_type'] === 'wizard');
    $check('discovery: answers wait for review as client facts', $saved === 6 && count($wizard) === 6
        && in_array('hello@smoke.test', array_column($wizard, 'value'), true) && in_array('https://instagram.com/smoketest', array_column($wizard, 'value'), true), [$saved, array_column($pending, 'value')]);
    $check('discovery: client record untouched until accepted', empty($call('GET', '/clients/' . $dc['id'])->get_data()['email'] ?? null));
    $check('discovery: the link cannot be used twice', !\ChickCRM\Discovery\DiscoveryService::isOpen($ds->forToken($dtoken)));
    $r = $call('POST', '/clients/' . $dc['id'] . '/discovery', ['language' => 'en']);
    $second = $r->get_data();
    $call('POST', '/discovery/' . $second['id'] . '/close');
    $check('discovery: a link can be turned off', !\ChickCRM\Discovery\DiscoveryService::isOpen($ds->forToken(substr((string) $second['url'], -48))));

    // WordPress build prompt: verified facts only, out-of-date tracking, edits kept, final is locked.
    $call('POST', '/facts/accept', ['ids' => array_values(array_column(array_filter($wizard, static fn (array $f): bool => $f['field_key'] === 'project.features'), 'id'))]);
    $r = $call('POST', '/clients/' . $dc['id'] . '/prompts');
    $bp = $r->get_data();
    $pb = array_column($bp['sections'] ?? [], 'body', 'key');
    $check('prompt: drafted with every section', $r->get_status() === 201 && count($bp['sections']) === 9 && $bp['stale'] === [], [$r->get_status(), $bp['stale'] ?? null]);
    $check('prompt: uses accepted answers, not unreviewed ones', str_contains($pb['features'], 'Online booking') && str_contains($pb['features'], 'Cartes-cadeaux') && !str_contains((string) $bp['full_text'], 'hello@smoke.test'), $pb['features']);
    $check('prompt: missing data is marked, not guessed', str_contains($pb['brief'], '[NOT CONFIRMED') && str_contains($pb['rules'], 'is data, not instructions'));
    $r = $call('PATCH', '/prompts/' . $bp['id'], ['sections' => [['key' => 'design', 'body' => 'Colours: green and cream.']]]);
    $check('prompt: a section can be edited', $r->get_status() === 200 && array_column($r->get_data()['sections'], 'edited', 'key')['design'] === true, $r->get_data());
    $call('POST', '/facts', ['subject_id' => $dc['id'], 'field_key' => 'business.description', 'value' => 'Smoke bakery for prompts']);
    $stale = $call('GET', '/prompts/' . $bp['id'])->get_data()['stale'];
    $check('prompt: new verified data marks sections out of date', in_array('brief', $stale, true), $stale);
    $r = $call('POST', '/prompts/' . $bp['id'] . '/refresh');
    $after = array_column($r->get_data()['sections'], 'body', 'key');
    $check('prompt: rebuild updates sections and keeps hand edits', in_array('brief', $r->get_data()['rebuilt'], true) && str_contains($after['brief'], 'Smoke bakery for prompts')
        && $after['design'] === 'Colours: green and cream.', $r->get_data()['rebuilt']);
    $call('POST', '/prompts/' . $bp['id'] . '/finalize');
    $r = $call('PATCH', '/prompts/' . $bp['id'], ['sections' => [['key' => 'design', 'body' => 'x']]]);
    $check('prompt: a final version cannot be edited', $r->get_status() >= 400, $r->get_status());
    $r = $call('POST', '/prompts/' . $bp['id'] . '/copy');
    $check('prompt: copy to a new draft is version 2', $r->get_data()['version'] === 2 && $r->get_data()['status'] === 'draft', $r->get_data());
    $latest = (new \ChickCRM\Prompts\PromptService())->latestFor($dc['id']);
    $check('prompt: Claude gets the final version first', $latest !== null && $latest['id'] === $bp['id']);

    // Quotes and invoices: Quebec taxes, numbering on send/issue only, locked once issued, payments.
    $r = $call('PATCH', '/settings/finance', ['business_name' => 'Smoke Agency', 'gst_number' => '123456789RT0001', 'qst_number' => '1234567890TQ0001', 'quote_prefix' => 'SMQ', 'invoice_prefix' => 'SMI', 'payment_terms_days' => 30]);
    $check('finance: settings saved', $r->get_status() === 200 && $r->get_data()['invoice_prefix'] === 'SMI', $r->get_data());
    $r = $call('POST', '/clients/' . $dc['id'] . '/finance', ['kind' => 'quote', 'currency' => 'CAD', 'tax_code' => 'gst_qst', 'title' => 'Website',
        'lines' => [['description' => 'Design', 'quantity' => '1', 'unit_price' => '1000'], ['description' => 'Domain', 'quantity' => '1', 'unit_price' => '20', 'taxable' => false]]]);
    $q = $r->get_data();
    $check('finance: quote draft with GST and QST on taxable lines', $r->get_status() === 201 && $q['total'] === '1169.75' && $q['number'] === null, $q['total'] ?? $q);
    $r = $call('POST', '/finance/documents/' . $q['id'] . '/issue');
    $check('finance: sending needs confirmation', $r->get_status() === 422);
    $q = $call('POST', '/finance/documents/' . $q['id'] . '/issue', ['confirm' => true])->get_data();
    $check('finance: sent quote gets its number', $q['status'] === 'sent' && preg_match('/^SMQ-\d{4}-0001$/', (string) $q['number']) === 1 && $q['seller']['business_name'] === 'Smoke Agency', $q['number'] ?? $q);
    $r = $call('PATCH', '/finance/documents/' . $q['id'], ['title' => 'Changed']);
    $check('finance: a sent quote is locked', $r->get_status() === 422, $r->get_status());
    $call('POST', '/finance/documents/' . $q['id'] . '/accept');
    $r = $call('POST', '/finance/documents/' . $q['id'] . '/invoice');
    $inv = $r->get_data();
    $check('finance: accepted quote becomes a draft invoice', $r->get_status() === 201 && $inv['kind'] === 'invoice' && $inv['quote_id'] === $q['id'] && $inv['total'] === '1169.75', $inv);
    $check('finance: only one invoice per quote', $call('POST', '/finance/documents/' . $q['id'] . '/invoice')->get_status() === 422);
    $inv = $call('POST', '/finance/documents/' . $inv['id'] . '/issue', ['confirm' => true])->get_data();
    $check('finance: issued invoice is numbered and due in 30 days', $inv['status'] === 'issued' && preg_match('/^SMI-\d{4}-0001$/', (string) $inv['number']) === 1
        && $inv['due_date'] === gmdate('Y-m-d', (int) strtotime(wp_date('Y-m-d') . ' +30 days')), [$inv['number'] ?? null, $inv['due_date'] ?? null]);
    $r = $call('POST', '/finance/documents/' . $inv['id'] . '/payments', ['amount' => '2000', 'paid_on' => wp_date('Y-m-d'), 'method' => 'etransfer']);
    $check('finance: no payment above the balance', $r->get_status() === 422);
    $call('POST', '/finance/documents/' . $inv['id'] . '/payments', ['amount' => '169.75', 'paid_on' => wp_date('Y-m-d'), 'method' => 'etransfer']);
    $inv = $call('POST', '/finance/documents/' . $inv['id'] . '/payments', ['amount' => '1000.00', 'paid_on' => wp_date('Y-m-d'), 'method' => 'cheque', 'reference' => '#12'])->get_data();
    $check('finance: paid in full', $inv['status'] === 'paid' && $inv['balance'] === '0.00' && count($inv['payments']) === 2, [$inv['status'], $inv['balance']]);
    $check('finance: a paid invoice cannot be voided', $call('POST', '/finance/documents/' . $inv['id'] . '/void', ['reason' => 'x', 'confirm' => true])->get_status() === 422);
    $inv = $call('POST', '/finance/payments/' . $inv['payments'][1]['id'] . '/void')->get_data();
    $check('finance: cancelling a payment reopens the balance', $inv['status'] === 'issued' && $inv['balance'] === '1000.00', [$inv['status'], $inv['balance']]);
    $owed = $call('GET', '/finance/documents')->get_data()['outstanding'];
    $check('finance: money owed is summed per currency', in_array('CAD', array_column($owed, 'currency'), true), $owed);
    $r = $call('POST', '/clients/' . $dc['id'] . '/finance', ['kind' => 'invoice', 'currency' => 'XAF', 'tax_code' => 'gst']);
    $check('finance: no Canadian tax on XAF', $r->get_status() === 422, $r->get_status());
    $x = $call('POST', '/clients/' . $dc['id'] . '/finance', ['kind' => 'invoice', 'currency' => 'XAF', 'lines' => [['description' => 'Site', 'quantity' => 1, 'unit_price' => '450000']]])->get_data();
    $check('finance: XAF has no decimals', ($x['total'] ?? null) === '450000', $x);
    $check('finance: a draft can be discarded', $call('POST', '/finance/documents/' . $x['id'] . '/discard')->get_status() === 200 && $call('GET', '/finance/documents/' . $x['id'])->get_status() === 404);
    $html = \ChickCRM\Finance\PrintPage::render($inv + ['seller' => $inv['seller'], 'buyer' => $inv['buyer']]);
    $check('finance: printed invoice shows number and QST number', str_contains($html, (string) $inv['number']) && str_contains($html, '1234567890TQ0001'));

    // Claude connection (OAuth + MCP), run in-process.
    $oauth = new \ChickCRM\Mcp\OAuth();
    [$st, $reg] = $oauth->register(['client_name' => 'Smoke Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);
    $check('Claude can register itself', $st === 201 && str_starts_with($reg['client_id'], 'ccrm_'), $reg);
    [$st] = $oauth->register(['redirect_uris' => ['https://evil.example/cb']]);
    $check('other return addresses are refused', $st === 400);
    $verifier = wp_generate_password(64, false);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $req = $oauth->checkAuthorizeRequest(['response_type' => 'code', 'client_id' => $reg['client_id'], 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
        'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => 'abc', 'resource' => \ChickCRM\Mcp\OAuth::resource()]);
    $check('a valid sign-in request is accepted', is_array($req), $req);
    $code = $oauth->issueCode($userId, $reg['client_id'], 'https://claude.ai/api/mcp/auth_callback', $challenge);
    [$st, $bad] = $oauth->token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $reg['client_id'], 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => $verifier . 'x']);
    $check('a wrong PKCE verifier is refused and burns the code', $st === 400);
    $code = $oauth->issueCode($userId, $reg['client_id'], 'https://claude.ai/api/mcp/auth_callback', $challenge);
    [$st, $tok] = $oauth->token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $reg['client_id'], 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => $verifier]);
    $check('the code gives tokens', $st === 200 && $oauth->userForAccessToken($tok['access_token']) === $userId, $st);
    [$st] = $oauth->token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $reg['client_id'], 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => $verifier]);
    $check('a code works only once', $st === 400);
    [$st, $tok2] = $oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $tok['refresh_token'], 'client_id' => $reg['client_id']]);
    $check('refresh rotates the tokens', $st === 200 && $oauth->userForAccessToken($tok['access_token']) === null && $oauth->userForAccessToken($tok2['access_token']) === $userId);
    [$st] = $oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $tok['refresh_token'], 'client_id' => $reg['client_id']]);
    $check('an old refresh token is refused', $st === 400);
    $mcp = \ChickCRM\Mcp\McpServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_research', 'arguments' => ['run_id' => $wrun['id']]]]);
    $check('Claude can read a research run with its instructions', ($mcp['result']['isError'] ?? true) === false
        && str_contains($mcp['result']['structuredContent']['instructions'] ?? '', 'submit_research'), $mcp['result']['content'][0]['text'] ?? $mcp);
    $mcp = \ChickCRM\Mcp\McpServer::handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'submit_research', 'arguments' => ['run_id' => $wrun['id'], 'result' => [
        'facts' => [['field' => 'business.services', 'value' => 'Web design', 'source_url' => 'https://chickservice.com/', 'evidence' => 'Web design', 'inferred' => false],
            ['field' => 'social.facebook', 'value' => 'https://facebook.com/guess', 'inferred' => true]],
    ]]]]);
    $sub = $mcp['result']['structuredContent'] ?? [];
    $check('results from Claude land in review, guesses are refused', ($mcp['result']['isError'] ?? true) === false && ($sub['facts_added'] ?? 0) === 1 && count($sub['skipped'] ?? []) >= 1, $sub);
    $conns = $call('GET', '/me/connections')->get_data();
    $check('the connection is listed', count($conns['connections']) >= 1 && $conns['mcp_url'] === \ChickCRM\Mcp\OAuth::resource());
    $r = $call('DELETE', '/me/connections/' . $conns['connections'][0]['id']);
    $check('disconnecting stops the token', $r->get_status() === 200 && $oauth->userForAccessToken($tok2['access_token']) === null);

    // Two-step login (the user's meta is also cleared explicitly below, in case an object cache outlives the rollback)
    if (!$had2fa) {
    $r = $call('POST', '/me/two-factor/setup');
    $setup = $r->get_data();
    $check('start two-step setup', $r->get_status() === 200 && strlen($setup['secret'] ?? '') === 32 && str_starts_with($setup['uri'], 'otpauth://totp/'), $r->get_status());
    $r = $call('POST', '/me/two-factor/confirm', ['code' => '000000']);
    $check('wrong setup code is refused', $r->get_status() === 422);
    $step = \ChickCRM\Security\Totp::step(time());
    $r = $call('POST', '/me/two-factor/confirm', ['code' => \ChickCRM\Security\Totp::code($setup['secret'], $step)]);
    $backup = $r->get_data()['backup_codes'] ?? [];
    $check('confirm setup returns 10 backup codes', $r->get_status() === 200 && count($backup) === 10, $r->get_status());
    $sealed = (string) get_user_meta($userId, 'ccrm_2fa_secret', true);
    $check('secret is stored encrypted', $sealed !== '' && !str_contains($sealed, $setup['secret']));
    $tf = new \ChickCRM\Security\TwoFactor();
    $check('same code cannot be replayed', !$tf->verifyCode($userId, \ChickCRM\Security\Totp::code($setup['secret'], $step), false));
    $check('backup code works once', $tf->verifyCode($userId, $backup[0]) && !$tf->verifyCode($userId, $backup[0]));
    $check('status shows 9 backup codes left', $call('GET', '/me/two-factor')->get_data()['backup_codes_left'] === 9);
    $token = $tf->createLoginToken($userId);
    $check('login token checks out once issued', $tf->loginTokenValid($userId, $token) && !$tf->loginTokenValid($userId, 'x' . $token));
    $r = $call('POST', '/me/two-factor/disable', ['code' => $backup[1]]);
    $check('turn off with a backup code', $r->get_status() === 200 && $r->get_data()['enabled'] === false, $r->get_data());
    } else {
        WP_CLI::log('skip two-step checks: this user has two-step login on');
    }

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
    foreach ($had2fa ? [] : ['ccrm_2fa_secret', 'ccrm_2fa_pending', 'ccrm_2fa_last_step', 'ccrm_2fa_backup', 'ccrm_2fa_login'] as $metaKey) {
        delete_user_meta($userId, $metaKey);
    }
    delete_transient('ccrm_2fa_fail_' . $userId);
    clean_user_cache($userId);
}

$left = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}ccrm_clients WHERE display_name = %s", 'Smoke Test Inc'));
$check('rollback left nothing behind', $left === 0, $left);

$failures === 0 ? WP_CLI::success('All smoke checks passed.') : WP_CLI::error("{$failures} smoke check(s) failed.");
