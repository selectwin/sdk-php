<?php
/**
 * Generate src/Resource/<Tag>Resource.php (typed wrappers) + ResourceRegistry.php
 * from the generated core Api classes. Parses each op's signature + @param
 * docblock, derives an alias (get->retrieve, strip the resource noun), classifies
 * list/create/retrieve/update/passthrough, and emits wrappers delegating to the
 * core Api (with typed-error mapping + array->model coercion).
 *
 * Sub-account (marketplace) binding: an op whose core signature has
 * `$x_selectwin_account` (the optional `X-Selectwin-Account` header, declared by the
 * spec on the ops a platform may run as one of its sub-accounts) gets the resource's
 * bound account — by name in the typed wrappers (which also take an explicit
 * `?string $account = null` last), by position/name in the pass-through ones. An op
 * without that parameter never receives the account. The script refuses to write
 * anything if an op's Request builder sends the header but its signature has no
 * `$x_selectwin_account` (or the reverse).
 *
 * Run: php scripts/gen_resources.php   (after scripts/sync_core.php)
 */

$repo = dirname(__DIR__);
$apiDir = $repo . '/lib/Api';
$resDir = $repo . '/src/Resource';

$VERB_ALIAS = ['get' => 'retrieve'];
$RESERVED = ['raw', 'call', 'model', 'argsWithAccount', 'constructEvent'];
$ACCOUNT_PARAM = 'x_selectwin_account';
$ATTR_OVERRIDE = ['productsVariants' => 'variants'];

function splitCamel(string $s): array
{
    return preg_split('/(?<=[a-z0-9])(?=[A-Z])/', $s) ?: [$s];
}
function singular(string $w): string
{
    // `Companies` -> `Company` (so `getCompanyFees` in CompaniesApi is `companies->retrieveFees`); else drop an `s`.
    if (preg_match('/ies$/i', $w)) {
        return preg_replace('/ies$/i', 'y', $w);
    }
    return preg_replace('/s$/i', '', $w);
}

/**
 * Parse the params of `public function <op>(...)` -> [[name, hasDefault, pos], ...] (contentType dropped;
 * `pos` is the 0-based position in the real signature, contentType included).
 */
function parseParams(string $src, string $op): array
{
    if (!preg_match('/public function ' . preg_quote($op, '/') . '\s*\((.*?)\)\s*(?::|\{)/s', $src, $m)) {
        return [];
    }
    $raw = trim($m[1]);
    if ($raw === '') {
        return [];
    }
    $params = [];
    $pos = 0;
    foreach (explode(',', $raw) as $piece) {
        if (!preg_match('/\$(\w+)/', $piece, $mm)) {
            continue;
        }
        $name = $mm[1];
        if ($name === 'contentType') {
            $pos++;
            continue;
        }
        $params[] = ['name' => $name, 'hasDefault' => str_contains($piece, '='), 'pos' => $pos++];
    }
    return $params;
}

/** Find the @param type for $name in the docblock immediately above `function <op>`. */
function docParamType(string $src, string $op, string $name): ?string
{
    $pos = strpos($src, "public function {$op}(");
    if ($pos === false) {
        return null;
    }
    $start = strrpos(substr($src, 0, $pos), '/**');
    if ($start === false) {
        return null;
    }
    $doc = substr($src, $start, $pos - $start);
    if (preg_match('/@param\s+([\\\\A-Za-z0-9_]+)\s+\$' . preg_quote($name, '/') . '\b/', $doc, $m)) {
        return $m[1];
    }
    return null;
}

/** Does the `<op>Request` builder send the X-Selectwin-Account header? */
function requestSendsAccountHeader(string $src, string $op): bool
{
    $pos = strpos($src, "public function {$op}Request(");
    if ($pos === false) {
        return false;
    }
    $next = strpos($src, "\n    public function ", $pos + 1);
    $body = $next === false ? substr($src, $pos) : substr($src, $pos, $next - $pos);
    return str_contains($body, "\$headerParams['X-Selectwin-Account']");
}

function deriveAlias(string $op, array $nounWords, array $verbAlias): string
{
    $words = splitCamel($op);
    $verb = $verbAlias[strtolower($words[0])] ?? $words[0];
    $rest = [];
    foreach (array_slice($words, 1) as $w) {
        $lw = strtolower($w);
        if (in_array($lw, $nounWords, true) || in_array(singular($lw), $nounWords, true)) {
            continue;
        }
        $rest[] = ucfirst($w);
    }
    $alias = lcfirst($verb) . implode('', $rest);
    return $alias ?: $op;
}

// Method templates (nowdoc — $ stays literal; filled by sprintf with numbered args):
//   %1$s alias, %2$s core op, %3$s model class (body templates),
//   %4$s extra signature (`, ?string $account = null` when the op takes the header, else ''),
//   %5$s extra call argument (`, x_selectwin_account: …` when the op takes the header, else ''),
//   %6$s docblock line (only when the op takes the header, else '').
$TPL_LIST = <<<'PHP'
%6$s    public function %1$s(array $params = []%4$s): \Selectwin\Pagination\Paginator
    {
        $limit = (int) ($params['limit'] ?? 20);
        $offset = (int) ($params['offset'] ?? 0);
        return new \Selectwin\Pagination\Paginator(
            fn (int $l, int $o) => $this->call(fn () => $this->api->%2$s(limit: $l, offset: $o%5$s)),
            $limit,
            $offset,
        );
    }
PHP;
$TPL_BODY = <<<'PHP'
%6$s    public function %1$s(array|object $body%4$s)
    {
        return $this->call(fn () => $this->api->%2$s($this->model($body, %3$s::class)%5$s));
    }
PHP;
$TPL_ID = <<<'PHP'
%6$s    public function %1$s(string $id%4$s)
    {
        return $this->call(fn () => $this->api->%2$s($id%5$s));
    }
PHP;
$TPL_ID_BODY = <<<'PHP'
%6$s    public function %1$s(string $id, array|object $body%4$s)
    {
        return $this->call(fn () => $this->api->%2$s($id, $this->model($body, %3$s::class)%5$s));
    }
PHP;
$TPL_PASS = <<<'PHP'
    public function %1$s(mixed ...$args)
    {
        return $this->call(fn () => $this->api->%2$s(...$args));
    }
PHP;
// Pass-through for an op that takes the header: %3$d is the 0-based position of $x_selectwin_account.
$TPL_PASS_ACCOUNT = <<<'PHP'
    /** Sends the bound sub-account unless you pass `x_selectwin_account` (argument #%4$d, or by name). */
    public function %1$s(mixed ...$args)
    {
        return $this->call(fn () => $this->api->%2$s(...$this->argsWithAccount($args, %3$d)));
    }
PHP;
$ACCOUNT_SIG = ', ?string $account = null';
$ACCOUNT_ARG = ", {$ACCOUNT_PARAM}: \$account ?? \$this->account";
$ACCOUNT_DOC = "    /** @param string|null \$account the sub-account (bus_…) to act as; null = the client's bound account, if any */\n";
$TPL_CONSTRUCT_EVENT = <<<'PHP'
    /** Verify a webhook signature and return the typed event. */
    public function constructEvent(string $rawBody, ?string $signatureHeader, string $secret, array $options = []): \Selectwin\Webhook\Event
    {
        return \Selectwin\Webhook\WebhookSignature::constructEvent($rawBody, $signatureHeader, $secret, $options);
    }
PHP;

@mkdir($resDir, 0777, true);
$files = glob($apiDir . '/*Api.php');
sort($files);
$registry = [];
$outputs = [];
$totalOps = 0;
$accountOps = 0;
$errors = [];

foreach ($files as $file) {
    $src = file_get_contents($file);
    $class = basename($file, '.php');            // e.g. CustomersApi
    $base = preg_replace('/Api$/', '', $class);  // Customers
    $resClass = $base . 'Resource';
    $attr = lcfirst($base);
    $attr = $ATTR_OVERRIDE[$attr] ?? $attr;

    // Real ops = methods N where "<N>Request" also exists.
    preg_match_all('/public function (\w+)\s*\(/', $src, $mm);
    $names = array_unique($mm[1]);
    $ops = array_values(array_filter($names, fn ($n) => in_array($n . 'Request', $names, true)));
    sort($ops);

    $nounWords = [];
    foreach (splitCamel($base) as $w) {
        $nounWords[] = strtolower($w);
        $nounWords[] = singular(strtolower($w));
    }

    $methods = [];
    $used = [];
    foreach ($ops as $op) {
        $params = parseParams($src, $op);
        $required = array_values(array_filter($params, fn ($p) => !$p['hasDefault']));
        $names2 = array_map(fn ($p) => $p['name'], $params);
        $hasPaging = in_array('limit', $names2, true) && in_array('offset', $names2, true);
        $ids = array_values(array_filter($required, fn ($p) => str_ends_with($p['name'], '_id')));
        $bodies = array_values(array_filter($required, function ($p) use ($src, $op) {
            $t = docParamType($src, $op, $p['name']);
            return $t !== null && str_contains($t, '\\Model\\');
        }));

        $accountPos = null;
        foreach ($params as $p) {
            if ($p['name'] === $ACCOUNT_PARAM) {
                $accountPos = $p['pos'];
            }
        }
        if (($accountPos !== null) !== requestSendsAccountHeader($src, $op)) {
            $errors[] = "{$class}::{$op}: the X-Selectwin-Account header and the \${$ACCOUNT_PARAM} parameter disagree";
            continue;
        }
        if ($accountPos !== null) {
            $accountOps++;
        }
        // Extra signature / call argument / docblock for the typed templates (empty when the op lacks the header).
        $acc = $accountPos === null ? ['', '', ''] : [$ACCOUNT_SIG, $ACCOUNT_ARG, $ACCOUNT_DOC];

        $alias = deriveAlias($op, $nounWords, $VERB_ALIAS);
        if (in_array($alias, $RESERVED, true) || (isset($used[$alias]) && $used[$alias] !== $op)) {
            $alias = $op;
        }
        $used[$alias] = $op;
        $totalOps++;

        if ($hasPaging && count($required) === 0) {
            $methods[] = sprintf($TPL_LIST, $alias, $op, '', ...$acc);
        } elseif (count($required) === 1 && count($bodies) === 1) {
            $model = docParamType($src, $op, $bodies[0]['name']);
            $methods[] = sprintf($TPL_BODY, $alias, $op, $model, ...$acc);
        } elseif (count($required) === 1 && count($ids) === 1) {
            $methods[] = sprintf($TPL_ID, $alias, $op, '', ...$acc);
        } elseif (count($required) === 2 && count($ids) === 1 && count($bodies) === 1) {
            $model = docParamType($src, $op, $bodies[0]['name']);
            $methods[] = sprintf($TPL_ID_BODY, $alias, $op, $model, ...$acc);
        } elseif ($accountPos !== null) {
            $methods[] = sprintf($TPL_PASS_ACCOUNT, $alias, $op, $accountPos, $accountPos + 1);
        } else {
            $methods[] = sprintf($TPL_PASS, $alias, $op);
        }
    }

    if ($attr === 'webhooks') {
        $methods[] = $TPL_CONSTRUCT_EVENT;
    }

    $body = implode("\n\n", $methods);
    $php = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Selectwin\\Resource;\n\n"
        . "/**\n * GENERATED by scripts/gen_resources.php — DO NOT EDIT.\n"
        . " * Typed wrappers over \\Selectwin\\Api\\{$class}.\n */\n"
        . "final class {$resClass} extends AbstractResource\n{\n{$body}\n}\n";
    $outputs[$resDir . "/{$resClass}.php"] = $php;
    $registry[$attr] = [$class, $resClass];
}

if ($errors !== []) {
    fwrite(STDERR, "gen_resources: nothing written —\n  " . implode("\n  ", $errors) . "\n");
    exit(1);
}
foreach ($outputs as $path => $php) {
    file_put_contents($path, $php);
}

// Registry.
$rows = '';
foreach ($registry as $attr => [$apiClass, $resClass]) {
    $rows .= "        '{$attr}' => [\\Selectwin\\Api\\{$apiClass}::class, \\Selectwin\\Resource\\{$resClass}::class],\n";
}
$reg = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Selectwin\\Resource;\n\n"
    . "/**\n * GENERATED by scripts/gen_resources.php — DO NOT EDIT.\n"
    . " * attribute => [core Api class, DX resource class].\n */\n"
    . "final class ResourceRegistry\n{\n    /** @var array<string, array{0: class-string, 1: class-string}> */\n"
    . "    public const MAP = [\n{$rows}    ];\n}\n";
file_put_contents($resDir . '/ResourceRegistry.php', $reg);

// The client's `@property-read` block (one per resource, for IDEs and static analysis) is rewritten here, never by
// hand: a tag that is new in the spec lands on the client AND in its docblock (ResourceCoverageTest checks both).
$clientPath = $repo . '/src/SelectwinClient.php';
$client = (string) file_get_contents($clientPath);
$eol = str_contains($client, "\r\n") ? "\r\n" : "\n";
$props = '';
foreach ($registry as $attr => [, $resClass]) {
    $props .= " * @property-read \\Selectwin\\Resource\\{$resClass} \${$attr}{$eol}";
}
$found = 0;
$client = preg_replace_callback(
    '/(?: \* @property-read \\\\Selectwin\\\\Resource\\\\\w+ \$\w+\r?\n)+/',
    static fn (): string => $props,
    $client,
    1,
    $found,
);
if ($found !== 1) {
    fwrite(STDERR, "gen_resources: the @property-read block of src/SelectwinClient.php was not found\n");
    exit(1);
}
file_put_contents($clientPath, $client);

echo 'wrote ' . count($registry) . " resources, {$totalOps} ops ({$accountOps} take X-Selectwin-Account) -> src/Resource/\n";
