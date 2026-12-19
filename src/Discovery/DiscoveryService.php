<?php

declare(strict_types=1);

namespace ChickCRM\Discovery;

use ChickCRM\Activities\ActivityService;
use ChickCRM\Audit\AuditLog;
use ChickCRM\Clients\ClientRepository;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;
use ChickCRM\Reports\ReportText;
use ChickCRM\Research\FactRepository;
use ChickCRM\Research\FactService;

/**
 * The discovery wizard: David makes a private link for a client, the client answers only what the
 * CRM does not know yet, and each answer lands in the review queue as a fact from the client.
 */
final class DiscoveryService
{
    public const LINK_DAYS = 30;

    public function __construct(
        private readonly FormRepository $forms = new FormRepository(),
        private readonly ClientRepository $clients = new ClientRepository(),
        private readonly FactRepository $facts = new FactRepository(),
        private readonly FactService $factService = new FactService()
    ) {
    }

    /** @return array{questions: list<array<string, mixed>>, forms: list<array<string, mixed>>} */
    public function overview(string $clientId, string $lang = 'fr'): array
    {
        $client = $this->activeClient($clientId);
        $questions = [];
        foreach ($this->openQuestions($client) as $q) {
            $questions[] = Questions::describe($q['key'], $lang) + ['suggestion' => $q['suggestion']];
        }

        return [
            'questions' => $questions,
            'forms' => array_map(static fn (array $f): array => self::publicView($f), $this->forms->forClient($clientId)),
        ];
    }

    /**
     * Makes a new private link (and closes any older open one). The link is returned once.
     *
     * @param array<string, mixed> $input language?, keys? (a subset of the open questions)
     * @return array<string, mixed>
     */
    public function create(string $clientId, array $input): array
    {
        $client = $this->activeClient($clientId);
        if (isset($input['language']) && !in_array($input['language'], ReportText::LANGUAGES, true)) {
            throw new ValidationException(['language' => 'Choose English or French.']);
        }
        $lang = is_string($input['language'] ?? null) ? $input['language'] : 'fr';
        $open = $this->openQuestions($client);
        if (isset($input['keys'])) {
            if (!is_array($input['keys'])) {
                throw new ValidationException(['keys' => 'Choose the questions to ask.']);
            }
            $wanted = array_flip(array_filter($input['keys'], 'is_string'));
            $open = array_values(array_filter($open, static fn (array $q): bool => isset($wanted[$q['key']])));
        }
        if ($open === []) {
            throw new ValidationException(['keys' => 'There is nothing left to ask this client.']);
        }

        $token = bin2hex(random_bytes(24));
        $id = Uuid::v7();
        $now = current_time('mysql', true);
        $this->forms->insert($id, [
            'client_id' => $clientId,
            'token_hash' => hash('sha256', $token),
            'language' => $lang,
            'questions' => (string) wp_json_encode($open),
            'status' => 'open',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + self::LINK_DAYS * DAY_IN_SECONDS),
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->forms->closeOpen($clientId, $id, $now);
        $form = $this->forms->find($id) ?? [];
        AuditLog::record('create', 'ccrm_discovery_forms', $id, null, self::publicView($form));
        ActivityService::system('client', $clientId, 'discovery_link', sprintf('Discovery form link made (%d questions)', count($open)));

        return self::publicView($form) + ['url' => FormPage::url($token)];
    }

    /** @return array<string, mixed> */
    public function close(string $id): array
    {
        $form = $this->forms->find($id);
        if ($form === null) {
            throw new NotFoundException();
        }
        if ($form['status'] === 'open') {
            $this->forms->update($id, ['status' => 'closed', 'updated_at' => current_time('mysql', true)]);
            AuditLog::record('close', 'ccrm_discovery_forms', $id, ['status' => 'open'], ['status' => 'closed']);
        }

        return self::publicView($this->forms->find($id) ?? []);
    }

    /** @return array<string, mixed>|null The form behind a link, whatever its state. */
    public function forToken(string $token): ?array
    {
        if (preg_match('/^[0-9a-f]{48}$/', $token) !== 1) {
            return null;
        }

        return $this->forms->findByTokenHash(hash('sha256', $token));
    }

    /** @param array<string, mixed> $form */
    public static function isOpen(array $form): bool
    {
        return $form['status'] === 'open' && strtotime((string) $form['expires_at'] . ' UTC') >= time();
    }

    /**
     * Saves the client's answers. Every answer is checked first; if one is wrong nothing is saved
     * and the errors come back by question.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $post Raw form fields: q[key], other[key]
     * @return int Number of new facts recorded
     */
    public function submit(array $form, array $post): int
    {
        if (!self::isOpen($form)) {
            throw new ValidationException(['form' => 'closed']);
        }
        $client = $this->clients->find((string) $form['client_id']);
        if ($client === null || $client['archived_at'] !== null) {
            throw new ValidationException(['form' => 'closed']);
        }
        $lang = (string) $form['language'];
        $answers = is_array($post['q'] ?? null) ? $post['q'] : [];
        $others = is_array($post['other'] ?? null) ? $post['other'] : [];

        $errors = [];
        $toSave = [];
        foreach ($form['questions'] as $q) {
            $key = (string) ($q['key'] ?? '');
            if (!Questions::exists($key)) {
                continue;
            }
            $other = is_string($others[$key] ?? null) ? $others[$key] : '';
            [$values, $error] = Questions::answer($key, $answers[$key] ?? null, $other, $lang);
            if ($error !== null) {
                $errors[$key] = $error;
                continue;
            }
            foreach ($values as $field => $list) {
                foreach ($list as $value) {
                    $toSave[] = [$field, $value];
                }
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $note = $lang === 'en' ? 'Answered by the client in the discovery form.' : 'Réponse du client dans le formulaire de découverte.';
        $saved = 0;
        foreach ($toSave as [$field, $value]) {
            if ($this->factService->recordFromClient((string) $form['client_id'], $field, $value, $note) !== null) {
                $saved++;
            }
        }
        $now = current_time('mysql', true);
        $this->forms->update((string) $form['id'], ['status' => 'submitted', 'submitted_at' => $now, 'answered_count' => count($toSave), 'updated_at' => $now]);
        AuditLog::record('submit', 'ccrm_discovery_forms', (string) $form['id'], null, ['answers' => count($toSave), 'new_facts' => $saved]);
        ActivityService::system('client', (string) $form['client_id'], 'discovery_answered',
            sprintf('The client answered the discovery form: %d answers to review', $saved));

        return $saved;
    }

    /**
     * @param array<string, mixed> $client
     * @return list<array{key: string, suggestion: ?string}>
     */
    private function openQuestions(array $client): array
    {
        return Questions::pick($client, $this->facts->forSubject('client', (string) $client['id']));
    }

    /** @return array<string, mixed> */
    private function activeClient(string $clientId): array
    {
        $client = $this->clients->find($clientId);
        if ($client === null || $client['archived_at'] !== null) {
            throw new NotFoundException();
        }

        return $client;
    }

    /**
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    private static function publicView(array $form): array
    {
        unset($form['token_hash']);
        if (isset($form['status'], $form['expires_at']) && $form['status'] === 'open' && strtotime((string) $form['expires_at'] . ' UTC') < time()) {
            $form['status'] = 'expired';
        }
        $form['question_count'] = is_array($form['questions'] ?? null) ? count($form['questions']) : 0;
        unset($form['questions']);

        return $form;
    }
}
