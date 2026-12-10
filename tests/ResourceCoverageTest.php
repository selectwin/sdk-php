<?php

declare(strict_types=1);

namespace Selectwin\Test;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Selectwin\Resource\AbstractResource;
use Selectwin\Resource\ResourceRegistry;
use Selectwin\SelectwinClient;

/**
 * The resources cover the generated core, and the sub-account header goes exactly where the spec declares it.
 *
 * - every `lib/Api/*Api.php` is in {@see ResourceRegistry::MAP} and reachable on the client;
 * - every operation of every generated Api has a method on its resource;
 * - `X-Selectwin-Account` (the core's `$x_selectwin_account`) is sent by a bound client on the operations that
 *   declare it, never on the others (on a marketplace route it would make the platform act as the sub-account),
 *   never by an unbound client, and an explicit value wins over the bound one.
 *
 * A failure here usually means `php scripts/gen_resources.php` was not run after the core was synced.
 */
final class ResourceCoverageTest extends TestCase
{
    private const KEY = 'sk_test_abc';
    private const HEADER = 'X-Selectwin-Account';
    private const PARAM = 'x_selectwin_account';
    private const BOUND = 'bus_bound1';
    private const OTHER = 'bus_other2';
    /** Public methods of a generated core Api that are not operations. */
    private const API_INFRA = ['__construct', 'getConfig', 'setHostIndex', 'getHostIndex'];
    /** What the generator emits next to each operation N: NWithHttpInfo, NAsync, NAsyncWithHttpInfo, NRequest. */
    private const VARIANTS = ['WithHttpInfo', 'Async', 'AsyncWithHttpInfo', 'Request'];

    // ---------------------------------------------------------------- coverage

    public function testEveryGeneratedApiIsInTheRegistryAndReachableOnTheClient(): void
    {
        $files = glob(dirname(__DIR__) . '/lib/Api/*Api.php') ?: [];
        $this->assertNotEmpty($files, 'no generated core Api found under lib/Api');

        $registered = array_column(ResourceRegistry::MAP, 0);
        foreach ($files as $file) {
            $class = 'Selectwin\\Api\\' . basename($file, '.php');
            $this->assertContains($class, $registered, "{$class} is generated but not in ResourceRegistry::MAP");
        }
        $this->assertCount(count($files), ResourceRegistry::MAP, 'ResourceRegistry::MAP lists an Api that is not generated');

        $sw = new SelectwinClient(self::KEY, ['handler' => new MockHandler()]);
        $doc = (string) (new \ReflectionClass(SelectwinClient::class))->getDocComment();
        foreach (ResourceRegistry::MAP as $attr => [$apiClass, $resClass]) {
            $this->assertTrue(isset($sw->{$attr}), "\$sw->{$attr} is not reachable");
            $resource = $sw->{$attr};
            $this->assertInstanceOf($resClass, $resource);
            $this->assertInstanceOf(AbstractResource::class, $resource);
            $this->assertInstanceOf($apiClass, $resource->raw());
            $this->assertStringContainsString(
                '@property-read \\' . $resClass . ' $' . $attr,
                $doc,
                "SelectwinClient's docblock does not declare \$sw->{$attr}",
            );
        }
    }

    public function testEveryOperationHasAMethodOnItsResource(): void
    {
        $total = 0;
        foreach (ResourceRegistry::MAP as $attr => [$apiClass, $resClass]) {
            $covered = self::resourceMethodsByOperation($resClass);
            foreach (self::operations($apiClass) as $op) {
                $total++;
                $this->assertArrayHasKey($op, $covered, "{$apiClass}::{$op}() has no method on \$sw->{$attr}");
            }
        }
        $this->assertGreaterThan(0, $total, 'no operation found in the generated core');
    }

    /** Static check of every wrapper: the account goes to `$x_selectwin_account` exactly when the operation has it. */
    public function testTheAccountIsWiredExactlyOnTheOperationsThatDeclareIt(): void
    {
        $declaring = 0;
        foreach (ResourceRegistry::MAP as $attr => [$apiClass, $resClass]) {
            $covered = self::resourceMethodsByOperation($resClass);
            foreach (self::operations($apiClass) as $op) {
                $method = $covered[$op] ?? null;
                if ($method === null) {
                    continue; // reported by testEveryOperationHasAMethodOnItsResource
                }
                $position = self::accountPosition(new \ReflectionMethod($apiClass, $op));
                $where = "\$sw->{$attr}->{$method->getName()}() -> {$apiClass}::{$op}()";

                // The core parameter is the header: the request builder sends X-Selectwin-Account iff it has it.
                $builder = self::source(new \ReflectionMethod($apiClass, $op . 'Request'));
                $this->assertSame(
                    $position !== null,
                    str_contains($builder, "\$headerParams['" . self::HEADER . "']"),
                    "{$apiClass}::{$op}(): the \$" . self::PARAM . ' parameter and the ' . self::HEADER . ' header disagree',
                );

                $body = self::source($method);
                $names = array_map(static fn (\ReflectionParameter $p) => $p->getName(), $method->getParameters());
                if ($position === null) {
                    $this->assertStringNotContainsString(self::PARAM, $body, "{$where} must never send the account");
                    $this->assertStringNotContainsString('argsWithAccount', $body, "{$where} must never send the account");
                    $this->assertNotContains('account', $names, "{$where} must not take an account it would not send");
                    continue;
                }

                $declaring++;
                if ($method->isVariadic()) {
                    $this->assertStringContainsString(
                        "argsWithAccount(\$args, {$position})",
                        $body,
                        "{$where}: the bound account must fill argument {$position} (0-based) of the core call",
                    );
                    continue;
                }
                $this->assertStringContainsString(
                    self::PARAM . ': $account ?? $this->account',
                    $body,
                    "{$where}: the bound account (or the explicit one) must reach the core call",
                );
                $params = $method->getParameters();
                $last = end($params);
                $this->assertNotFalse($last, "{$where} takes no explicit account");
                $this->assertSame('account', $last->getName(), "{$where}: the explicit account must be the last argument");
                $this->assertTrue($last->isOptional() && $last->allowsNull(), "{$where}: the explicit account must be optional");
            }
        }
        $this->assertGreaterThan(0, $declaring, 'no operation declares ' . self::HEADER . ': the core lost the header');
    }

    // ---------------------------------------------------------------- behaviour (MockHandler)

    public function testABoundClientSendsTheAccountOnAnOperationThatDeclaresIt(): void
    {
        [$sw, $mock] = $this->client();
        $sub = $sw->withAccount(self::BOUND);

        $this->assertNotSame($sw, $sub);
        $this->assertSame($sw->getHttpClient(), $sub->getHttpClient(), 'withAccount() must share the Guzzle client');
        $this->assertSame($sw->getConfiguration(), $sub->getConfiguration(), 'withAccount() must share the Configuration');

        $calls = [
            'typed (id)' => fn () => $sub->transactions->retrieve('tra_1'),
            'typed (list)' => fn () => $sub->transactions->list(['limit' => 5])->first(),
            'pass-through' => fn () => $sub->finance->retrieveBalance(),
            'pass-through (ids)' => fn () => $sub->subscriptions->retrieveItem('subs_1', 'sit_1'),
        ];
        foreach ($calls as $label => $call) {
            $req = $this->send($mock, $call);
            $this->assertSame(self::BOUND, $req->getHeaderLine(self::HEADER), "{$label}: the bound account was not sent");
        }
    }

    public function testTheAccountOptionBindsTheClient(): void
    {
        [$sw, $mock] = $this->client(['account' => self::BOUND]);
        $req = $this->send($mock, fn () => $sw->transactions->retrieve('tra_1'));
        $this->assertSame(self::BOUND, $req->getHeaderLine(self::HEADER));
    }

    public function testABoundClientNeverSendsTheAccountOnAMarketplaceOperation(): void
    {
        [$sw, $mock] = $this->client();
        $sub = $sw->withAccount(self::BOUND);

        $calls = [
            'marketplace (id)' => fn () => $sub->marketplace->retrieveSubAccount('bus_child1'),
            'marketplace (list)' => fn () => $sub->marketplace->listSubAccounts()->first(),
            'marketplace (pass-through)' => fn () => $sub->marketplace->retrieveStatus(),
            'utils' => fn () => $sub->utils->utilsMetadata(),
            'public pricing' => fn () => $sub->pricing->retrievePublic(),
        ];
        foreach ($calls as $label => $call) {
            $req = $this->send($mock, $call);
            $this->assertFalse($req->hasHeader(self::HEADER), "{$label}: the account must not be sent");
        }
    }

    public function testAnUnboundClientNeverSendsTheAccount(): void
    {
        [$sw, $mock] = $this->client();
        $sw->withAccount(self::BOUND); // binding a copy leaves this client as it was

        $calls = [
            'typed (id)' => fn () => $sw->transactions->retrieve('tra_1'),
            'typed (list)' => fn () => $sw->transactions->list()->first(),
            'pass-through' => fn () => $sw->finance->retrieveBalance(),
            'marketplace' => fn () => $sw->marketplace->retrieveSubAccount('bus_child1'),
        ];
        foreach ($calls as $label => $call) {
            $req = $this->send($mock, $call);
            $this->assertFalse($req->hasHeader(self::HEADER), "{$label}: an unbound client must not send the account");
        }
    }

    public function testAnExplicitAccountWinsOverTheBoundOne(): void
    {
        [$sw, $mock] = $this->client();
        $sub = $sw->withAccount(self::BOUND);

        $calls = [
            'typed (id)' => fn () => $sub->transactions->retrieve('tra_1', self::OTHER),
            'typed (named)' => fn () => $sub->transactions->retrieve('tra_1', account: self::OTHER),
            'typed (list)' => fn () => $sub->transactions->list([], self::OTHER)->first(),
            'pass-through (positional)' => fn () => $sub->finance->retrieveBalance(self::OTHER),
            'pass-through (named)' => fn () => $sub->finance->retrieveBalance(x_selectwin_account: self::OTHER),
            'pass-through (ids, positional)' => fn () => $sub->subscriptions->retrieveItem('subs_1', 'sit_1', self::OTHER),
            'unbound client, explicit' => fn () => $sw->transactions->retrieve('tra_1', self::OTHER),
        ];
        foreach ($calls as $label => $call) {
            $req = $this->send($mock, $call);
            $this->assertSame(self::OTHER, $req->getHeaderLine(self::HEADER), "{$label}: the explicit account must win");
        }
    }

    public function testAMalformedAccountIsRefused(): void
    {
        foreach (['', 'bus_', 'acc_1', 'BUS_1', 'bus_a-b', ' bus_1', "bus_1\n"] as $bad) {
            $label = json_encode($bad);
            try {
                (new SelectwinClient(self::KEY, ['handler' => new MockHandler()]))->withAccount($bad);
                $this->fail("withAccount({$label}) must be refused");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
            try {
                new SelectwinClient(self::KEY, ['handler' => new MockHandler(), 'account' => $bad]);
                $this->fail("the account option {$label} must be refused");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** The list wrappers pass limit/offset by name: listCards() does not take them first. */
    public function testListPassesLimitAndOffsetByName(): void
    {
        [$sw, $mock] = $this->client();
        $query = $this->send($mock, fn () => $sw->cards->list(['limit' => 5, 'offset' => 10])->first())->getUri()->getQuery();
        parse_str($query, $q);
        $this->assertSame('5', $q['limit'] ?? null);
        $this->assertSame('10', $q['offset'] ?? null);
        $this->assertArrayNotHasKey('daterange', $q);
    }

    // ---------------------------------------------------------------- helpers

    /** @return array{0: SelectwinClient, 1: MockHandler} */
    private function client(array $options = []): array
    {
        $ok = static fn () => new Response(200, ['Content-Type' => 'application/json'], '{}');
        $mock = new MockHandler(array_fill(0, 32, $ok));
        return [new SelectwinClient(self::KEY, ['handler' => $mock, 'max_retries' => 0] + $options), $mock];
    }

    /** Run one SDK call and return the request it sent (the response body is not what these tests are about). */
    private function send(MockHandler $mock, callable $call): RequestInterface
    {
        $before = $mock->count();
        try {
            $call();
        } catch (\Throwable $e) {
            if ($mock->count() === $before) {
                throw $e; // nothing was sent: a real failure, not a body the model could not parse
            }
        }
        $this->assertSame($before - 1, $mock->count(), 'exactly one request must be sent');
        $req = $mock->getLastRequest();
        $this->assertNotNull($req);
        return $req;
    }

    /**
     * The operation methods of a generated core Api. An operation N comes with its four variants; telling them apart
     * by suffix alone would drop the real operations whose name ends in "Request" (e.g. the marketplace's
     * cancelSubAccountClosureRequest). Any other public method fails the test, so a new kind is never skipped.
     *
     * @return list<string>
     */
    private static function operations(string $apiClass): array
    {
        $public = [];
        foreach ((new \ReflectionClass($apiClass))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->getDeclaringClass()->getName() === $apiClass) {
                $public[$m->getName()] = true;
            }
        }

        $ops = [];
        $explained = array_fill_keys(self::API_INFRA, true);
        foreach (array_keys($public) as $name) {
            foreach (self::VARIANTS as $suffix) {
                if (!isset($public[$name . $suffix])) {
                    continue 2;
                }
            }
            $ops[] = $name;
            $explained[$name] = true;
            foreach (self::VARIANTS as $suffix) {
                $explained[$name . $suffix] = true;
            }
        }
        self::assertSame(
            [],
            array_values(array_diff(array_keys($public), array_keys($explained))),
            "{$apiClass}: public methods that are neither an operation, one of its variants nor infrastructure",
        );
        sort($ops);
        return $ops;
    }

    /** @return array<string, \ReflectionMethod> core operation => the resource method that calls it */
    private static function resourceMethodsByOperation(string $resClass): array
    {
        $map = [];
        foreach ((new \ReflectionClass($resClass))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->getDeclaringClass()->getName() !== $resClass) {
                continue;
            }
            if (preg_match_all('/\$this->api->(\w+)\(/', self::source($m), $mm) > 0) {
                foreach ($mm[1] as $op) {
                    $map[$op] = $m;
                }
            }
        }
        return $map;
    }

    private static function accountPosition(\ReflectionMethod $op): ?int
    {
        foreach ($op->getParameters() as $p) {
            if ($p->getName() === self::PARAM) {
                return $p->getPosition();
            }
        }
        return null;
    }

    private static function source(\ReflectionMethod $m): string
    {
        $lines = file((string) $m->getFileName()) ?: [];
        return implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
    }
}
