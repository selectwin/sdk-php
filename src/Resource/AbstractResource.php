<?php

declare(strict_types=1);

namespace Selectwin\Resource;

use Selectwin\ApiException as CoreApiException;
use Selectwin\Exception\ErrorFactory;
use Selectwin\ObjectSerializer;

/**
 * Base for the generated resource wrappers. Wraps a generated core Api,
 * translating {@see CoreApiException} into the typed SDK exception hierarchy and
 * coercing array request bodies into their generated models.
 *
 * A resource may be bound to a marketplace sub-account (`bus_…`). The generated
 * wrappers then pass it as the core `$x_selectwin_account` argument — which sends
 * the `X-Selectwin-Account` header — on the operations that declare that header,
 * and only on those. A value the caller passes explicitly always wins.
 */
abstract class AbstractResource
{
    public function __construct(protected object $api, protected ?string $account = null) {}

    /**
     * Escape hatch: the underlying generated core Api (all `operationId` methods).
     * The core does not know the bound account: pass `$x_selectwin_account` yourself there.
     */
    public function raw(): object
    {
        return $this->api;
    }

    /** Run a core call, mapping core exceptions to typed SDK exceptions. */
    protected function call(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (CoreApiException $e) {
            throw ErrorFactory::fromApiException($e);
        }
    }

    /** Coerce a plain array/object request body into its generated model. */
    protected function model(mixed $body, string $class): mixed
    {
        if ($body instanceof $class) {
            return $body;
        }
        if (is_object($body) && !($body instanceof \stdClass)) {
            return $body;
        }
        $data = json_decode(json_encode($body)); // deep stdClass for nested objects
        return ObjectSerializer::deserialize($data, $class, null);
    }

    /**
     * For the pass-through wrappers (`mixed ...$args`): fill the core `$x_selectwin_account`
     * argument — at `$position` (0-based) or by name — with the bound account, unless the
     * caller already passed a non-null value there. Only emitted for operations that declare
     * the header, so the account never reaches an operation that does not.
     *
     * @param array<int|string, mixed> $args
     * @return array<int|string, mixed>
     */
    protected function argsWithAccount(array $args, int $position): array
    {
        if ($this->account === null) {
            return $args;
        }
        if (array_key_exists('x_selectwin_account', $args)) {
            $args['x_selectwin_account'] ??= $this->account;
        } elseif (array_key_exists($position, $args)) {
            $args[$position] ??= $this->account;
        } else {
            $args['x_selectwin_account'] = $this->account;
        }
        return $args;
    }
}
