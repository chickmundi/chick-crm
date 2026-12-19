<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Finance\FinanceService;
use ChickCRM\Finance\FinanceSettings;
use ChickCRM\Finance\Taxes;
use WP_REST_Request;
use WP_REST_Server;

/**
 * /finance/documents[?kind=&client_id=&status=], /clients/{id}/finance, /finance/documents/{id}[/action],
 * /finance/documents/{id}/payments, /finance/payments/{id}/void, /finance/meta, /settings/finance
 *
 * Reading needs finance read access; every change needs finance write access (owner and accountant).
 */
final class FinanceController
{
    use RestHelpers;

    private const UUID = '(?P<id>[0-9a-fA-F-]{36})';

    public function __construct(private readonly FinanceService $finance = new FinanceService())
    {
    }

    public function registerRoutes(): void
    {
        $ns = ClientsController::NAMESPACE;
        $read = self::can(Capabilities::FINANCE_READ);
        $write = self::can(Capabilities::FINANCE_WRITE);
        $notFound = 'Document not found.';

        register_rest_route($ns, '/finance/meta', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => static fn () => self::respond(static function (): array {
                $s = FinanceSettings::get();
                return [
                    'tax_codes' => Taxes::describe(),
                    'payment_methods' => FinanceService::PAYMENT_METHODS,
                    'default_tax_code' => $s['default_tax_code'],
                    'ready' => trim((string) $s['business_name']) !== '',
                    'has_gst_number' => trim((string) $s['gst_number']) !== '',
                    'has_qst_number' => trim((string) $s['qst_number']) !== '',
                ];
            }),
            'permission_callback' => $read,
        ]);
        register_rest_route($ns, '/finance/documents', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->finance->list([
                'kind' => $r->get_param('kind'),
                'client_id' => $r->get_param('client_id'),
                'status' => $r->get_param('status'),
            ])),
            'permission_callback' => $read,
            'args' => [
                'kind' => ['type' => 'string', 'default' => ''],
                'client_id' => ['type' => 'string', 'default' => ''],
                'status' => ['type' => 'string', 'default' => ''],
            ],
        ]);
        register_rest_route($ns, '/clients/' . self::UUID . '/finance', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->finance->create(self::uuidParam($r), self::body($r)), 201, 'Client not found.'),
            'permission_callback' => $write,
        ]);
        register_rest_route($ns, '/finance/documents/' . self::UUID, [
            ['methods' => WP_REST_Server::READABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->finance->get(self::uuidParam($r)), 200, $notFound), 'permission_callback' => $read],
            ['methods' => WP_REST_Server::EDITABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->finance->update(self::uuidParam($r), self::body($r)), 200, $notFound), 'permission_callback' => $write],
        ]);
        $actions = [
            'issue' => fn (string $id, array $b): array => $this->finance->issue($id, $b),
            'accept' => fn (string $id): array => $this->finance->decide($id, 'accepted'),
            'decline' => fn (string $id): array => $this->finance->decide($id, 'declined'),
            'invoice' => fn (string $id): array => $this->finance->invoiceFromQuote($id),
            'duplicate' => fn (string $id): array => $this->finance->duplicate($id),
            'void' => fn (string $id, array $b): array => $this->finance->void($id, $b),
            'discard' => function (string $id): array {
                $this->finance->discard($id);
                return ['discarded' => true];
            },
            'payments' => fn (string $id, array $b): array => $this->finance->addPayment($id, $b),
        ];
        foreach ($actions as $action => $call) {
            $creates = in_array($action, ['invoice', 'duplicate', 'payments'], true);
            register_rest_route($ns, '/finance/documents/' . self::UUID . '/' . $action, [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $call(self::uuidParam($r), self::body($r)), $creates ? 201 : 200, $notFound),
                'permission_callback' => $write,
            ]);
        }
        register_rest_route($ns, '/finance/payments/' . self::UUID . '/void', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->finance->voidPayment(self::uuidParam($r)), 200, 'Payment not found.'),
            'permission_callback' => $write,
        ]);
        register_rest_route($ns, '/settings/finance', [
            ['methods' => WP_REST_Server::READABLE, 'callback' => static fn () => self::respond(static fn (): array => FinanceSettings::get()), 'permission_callback' => self::can(Capabilities::SETTINGS_MANAGE)],
            ['methods' => WP_REST_Server::EDITABLE, 'callback' => static fn (WP_REST_Request $r) => self::respond(static fn (): array => FinanceSettings::update(self::body($r))), 'permission_callback' => self::can(Capabilities::SETTINGS_MANAGE)],
        ]);
    }
}
