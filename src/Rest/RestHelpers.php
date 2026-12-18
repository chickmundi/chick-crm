<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\ValidationException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Shared plumbing for the CRM's REST controllers.
 */
trait RestHelpers
{
    /** Permission callback: logged-in user with CRM access and the specific capability. */
    public static function can(string $capability): callable
    {
        return static fn (): bool => current_user_can(Capabilities::ACCESS) && current_user_can($capability);
    }

    /** @return array<string, mixed> */
    private static function body(WP_REST_Request $request): array
    {
        // Core returns null when the body is not JSON, despite the documented array type.
        /** @var mixed $json */
        $json = $request->get_json_params();

        return is_array($json) ? $json : [];
    }

    private static function uuidParam(WP_REST_Request $request, string $name = 'id'): string
    {
        return strtolower((string) $request->get_param($name));
    }

    /**
     * Runs a service call and maps domain exceptions to REST errors.
     *
     * @param callable(): mixed $call
     */
    private static function respond(callable $call, int $status = 200, string $notFound = 'Not found.'): WP_REST_Response|WP_Error
    {
        try {
            return new WP_REST_Response($call(), $status);
        } catch (ValidationException $e) {
            return new WP_Error('ccrm_invalid', $e->getMessage(), ['status' => 422, 'fields' => $e->errors]);
        } catch (NotFoundException) {
            return new WP_Error('ccrm_not_found', $notFound, ['status' => 404]);
        }
    }

    /** @return array<string, array<string, mixed>> */
    private static function paging(int $maxPerPage = 200): array
    {
        return [
            'page' => ['type' => 'integer', 'default' => 1, 'minimum' => 1],
            'per_page' => ['type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => $maxPerPage],
        ];
    }
}
