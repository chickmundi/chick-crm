<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;
use ChickCRM\Research\CompetitorRepository;
use ChickCRM\Research\FactFields;
use ChickCRM\Research\FactRepository;
use ChickCRM\Research\FactService;
use ChickCRM\Research\Provenance;
use ChickCRM\Research\ResearchService;
use ChickCRM\Research\RunRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * /research/runs[/{id}[/import|/pick|/google]], /clients/{id}/facts, /facts[/{id}/{action}],
 * /clients/{id}/competitors, /competitors/{id}, /fact-fields
 */
final class ResearchController
{
    use RestHelpers;

    private const UUID = '(?P<id>[0-9a-fA-F-]{36})';

    public function __construct(
        private readonly ResearchService $research = new ResearchService(),
        private readonly FactService $facts = new FactService()
    ) {
    }

    public function registerRoutes(): void
    {
        $ns = ClientsController::NAMESPACE;
        $read = self::can(Capabilities::CLIENTS_READ);
        $write = self::can(Capabilities::CLIENTS_WRITE);
        $run = static fn (): bool => current_user_can(Capabilities::ACCESS)
            && current_user_can(Capabilities::RESEARCH_RUN) && current_user_can(Capabilities::CLIENTS_WRITE);

        register_rest_route($ns, '/fact-fields', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => static function (): WP_REST_Response {
                $fields = [];
                foreach (FactFields::all() as $key => $f) {
                    $fields[] = ['key' => $key, 'label' => $f['label'], 'group' => $f['group'], 'kind' => $f['kind'], 'multi' => $f['multi'], 'client_field' => $f['client'] ?? null];
                }
                return new WP_REST_Response(['fields' => $fields, 'groups' => FactFields::GROUPS]);
            },
            'permission_callback' => $read,
        ]);
        register_rest_route($ns, '/research/runs', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'index'],
                'permission_callback' => $read,
                'args' => ['client_id' => ['type' => 'string', 'default' => '']],
            ],
            ['methods' => WP_REST_Server::CREATABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->research->start(self::body($r)), 201), 'permission_callback' => $run],
        ]);
        register_rest_route($ns, '/research/runs/' . self::UUID, [
            ['methods' => WP_REST_Server::READABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->research->get(self::uuidParam($r)), 200, 'Research not found.'), 'permission_callback' => $read],
            ['methods' => WP_REST_Server::EDITABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->research->setStatus(self::uuidParam($r), self::str(self::body($r), 'status')), 200, 'Research not found.'), 'permission_callback' => $run],
        ]);
        register_rest_route($ns, '/research/runs/' . self::UUID . '/import', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->research->import(self::uuidParam($r), self::str(self::body($r), 'answer')), 200, 'Research not found.'),
            'permission_callback' => $run,
        ]);
        register_rest_route($ns, '/research/runs/' . self::UUID . '/google', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->research->googleLookup(self::uuidParam($r)), 200, 'Research not found.'),
            'permission_callback' => $run,
        ]);
        register_rest_route($ns, '/research/runs/' . self::UUID . '/pick', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->research->pick(self::uuidParam($r), self::body($r)), 200, 'Research not found.'),
            'permission_callback' => $run,
        ]);

        register_rest_route($ns, '/clients/' . self::UUID . '/facts', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$this, 'clientFacts'],
            'permission_callback' => $read,
            'args' => ['status' => ['type' => 'string', 'default' => ''], 'run_id' => ['type' => 'string', 'default' => '']],
        ]);
        register_rest_route($ns, '/facts', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->facts->addManual(self::body($r)), 201),
            'permission_callback' => $write,
        ]);
        register_rest_route($ns, '/facts/accept', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'acceptMany'],
            'permission_callback' => $write,
        ]);
        register_rest_route($ns, '/facts/' . self::UUID . '/(?P<action>accept|reject|needs-confirmation|reopen|correct)', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'factAction'],
            'permission_callback' => $write,
        ]);

        register_rest_route($ns, '/clients/' . self::UUID . '/competitors', [
            ['methods' => WP_REST_Server::READABLE, 'callback' => fn (WP_REST_Request $r) => new WP_REST_Response((new CompetitorRepository())->forClient(self::uuidParam($r))), 'permission_callback' => $read],
            ['methods' => WP_REST_Server::CREATABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->research->addCompetitor(self::uuidParam($r), self::body($r)), 201, 'Client not found.'), 'permission_callback' => $write],
        ]);
        register_rest_route($ns, '/competitors/' . self::UUID, [
            'methods' => WP_REST_Server::EDITABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->research->setCompetitorStatus(self::uuidParam($r), self::str(self::body($r), 'status')), 200, 'Competitor not found.'),
            'permission_callback' => $write,
        ]);
    }

    public function index(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $clientId = strtolower((string) $request->get_param('client_id'));
        if ($clientId !== '' && !Uuid::isValid($clientId)) {
            return new WP_Error('ccrm_invalid', 'Invalid filter.', ['status' => 422, 'fields' => ['client_id' => 'Invalid reference.']]);
        }

        return new WP_REST_Response((new RunRepository())->list($clientId !== '' ? $clientId : null));
    }

    public function clientFacts(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $status = (string) $request->get_param('status');
        $runId = strtolower((string) $request->get_param('run_id'));
        $statuses = $status === 'review' ? ['unverified', 'ai_assumption', 'needs_confirmation']
            : ($status !== '' ? explode(',', $status) : null);
        if ($statuses !== null && array_diff($statuses, Provenance::STATUSES) !== []) {
            return new WP_Error('ccrm_invalid', 'Invalid filter.', ['status' => 422, 'fields' => ['status' => 'Unknown status.']]);
        }
        if ($runId !== '' && !Uuid::isValid($runId)) {
            return new WP_Error('ccrm_invalid', 'Invalid filter.', ['status' => 422, 'fields' => ['run_id' => 'Invalid reference.']]);
        }

        return new WP_REST_Response((new FactRepository())->forSubject('client', self::uuidParam($request), $statuses, $runId !== '' ? $runId : null));
    }

    public function factAction(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);
        $body = self::body($request);

        return self::respond(fn (): array => match ((string) $request->get_param('action')) {
            'accept' => $this->facts->accept($id),
            'reject' => $this->facts->setStatus($id, 'rejected'),
            'needs-confirmation' => $this->facts->setStatus($id, 'needs_confirmation'),
            'reopen' => $this->facts->setStatus($id, 'unverified'),
            'correct' => $this->facts->correct($id, self::str($body, 'value')),
            default => throw new NotFoundException(),
        }, 200, 'Fact not found.');
    }

    public function acceptMany(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $ids = self::body($request)['ids'] ?? null;
        if (!is_array($ids) || $ids === [] || array_filter($ids, static fn ($id): bool => !is_string($id) || !Uuid::isValid($id)) !== []) {
            return new WP_Error('ccrm_invalid', 'Send a list of fact ids.', ['status' => 422, 'fields' => ['ids' => 'Send a list of fact ids.']]);
        }

        return new WP_REST_Response($this->facts->acceptMany(array_values(array_map('strtolower', $ids))));
    }

    /** @param array<string, mixed> $body */
    private static function str(array $body, string $key): string
    {
        $value = $body[$key] ?? '';
        if (!is_string($value)) {
            throw new ValidationException([$key => 'Must be text.']);
        }

        return $value;
    }
}
