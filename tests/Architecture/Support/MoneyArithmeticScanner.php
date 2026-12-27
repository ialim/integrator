<?php

namespace Tests\Architecture\Support;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\NodeFinder;

/**
 * AD-7: only Pricing multiplies, divides or takes a percentage of money.
 * Everywhere else this flags:
 *
 * - decimal functions and types: bc*(), gmp_*(), `BcMath\Number`, `Brick\Math`;
 * - `*`, `/`, `%`, `**`, their assigning forms, and intdiv(), fdiv(), fmod(),
 *   pow(), round(), floor(), ceil() and array_product() on something that is
 *   money, and an average of a money column;
 * - the same inside SQL text.
 *
 * PHP carries no unit of measure, so money is told by its name ("$costUsd",
 * "->sellingPrice", "['vat']"), by the `Money` type, and by being assigned
 * from either within one method, by destructuring or foreach included. A
 * property typed `Money` is money throughout its class. Blade templates are read too. In the Shared
 * Money type itself, decimals may be added, compared and rounded, but not
 * multiplied or divided.
 */
final class MoneyArithmeticScanner
{
    private const MONEY = 'App\\Modules\\Shared\\Money\\Money';

    /** Words that make a name money, or a percentage or rate that is applied to money. */
    private const MONEY_WORDS = [
        'money', 'naira', 'ngn', 'kobo', 'usd', 'dollar', 'dollars', 'cents', 'price', 'prices', 'cost', 'costs', 'amount', 'amounts',
        'markup', 'markups', 'vat', 'tax', 'taxes', 'margin', 'margins', 'discount', 'discounts', 'fee', 'fees', 'rate', 'rates',
        'percent', 'percentage', 'percentages', 'subtotal', 'subtotals', 'balance', 'balances', 'refund', 'refunds', 'spread', 'payable', 'wholesale',
    ];

    /** "total" alone counts anything; after one of these it is money. */
    private const TOTALS_OF = ['line', 'grand', 'order', 'cart', 'invoice', 'quote'];

    /** A name that ends in one of these is about money but is not an amount: "$priceCount". */
    private const NOT_AMOUNTS = ['count', 'id', 'ids', 'index', 'key', 'version', 'width', 'length', 'days', 'hours', 'minutes', 'seconds', 'page', 'pages', 'at', 'on'];

    private const DIVIDING_FUNCTIONS = ['intdiv', 'fdiv', 'fmod', 'pow', 'round', 'floor', 'ceil', 'array_product'];

    /** Functions whose answer is a count or text, whatever they are given. */
    private const COUNTING_FUNCTIONS = ['count', 'sizeof', 'strlen', 'mb_strlen', 'strpos', 'mb_strpos'];

    private const DECIMAL_CLASSES = ['BcMath\\', 'Brick\\Math\\', 'Brick\\Money\\'];

    /** The decimal steps the Shared Money type leaves to Pricing. */
    private const DECIMAL_MULTIPLYING = ['mul', 'div', 'mod', 'divmod', 'pow', 'powmod', 'sqrt', 'bcmul', 'bcdiv', 'bcmod', 'bcdivmod', 'bcpow', 'bcpowmod', 'bcsqrt'];

    private const SQL_VERB = '/^\s*(?:select|insert|update|delete|with|create|alter)\b/i';

    private const RAW_METHODS = [
        'raw', 'statement', 'unprepared', 'affectingstatement', 'select', 'selectone', 'scalar', 'selectraw', 'whereraw', 'orwhereraw', 'havingraw', 'orhavingraw',
        'orderbyraw', 'groupbyraw', 'fromraw', 'rawvalue',
        'storedas', 'virtualas', 'generatedas',
    ];

    /** SQL functions whose answer is a count or a yes or no, whatever they are given. */
    private const SQL_COUNTING = ['count', 'length', 'char_length', 'octet_length', 'position', 'strpos', 'exists', 'row_number', 'rank', 'dense_rank'];

    /** SQL functions that divide or round what they are given. */
    private const SQL_DIVIDING = ['div', 'mod', 'power', 'avg', 'round', 'ceil', 'ceiling', 'floor', 'trunc', 'numeric_mul', 'numeric_div'];

    /** What makes an SQL expression a yes or no, or ends it. */
    private const SQL_NOT_A_VALUE = [
        '<', '>', '=', '!', 'and', 'or', 'not', 'is', 'in', 'like', 'ilike', 'between', 'select', 'from', 'where', 'on', 'having', 'group', 'order', 'by',
        'set', 'as', 'values', 'check', 'when', 'then', 'else', 'limit', 'returning', 'union', 'using', 'case',
    ];

    /**
     * @param  list<string>  $roots
     * @param  list<string>  $exempt  path fragments where money arithmetic belongs (Pricing)
     * @param  list<string>  $kernel  path fragments that may add, compare and round decimals (the Shared Money type)
     * @return list<Violation>
     */
    public function scan(array $roots, array $exempt, array $kernel = []): array
    {
        $violations = [];

        foreach (SourceFiles::in($roots, $exempt) as $file) {
            $isKernel = array_filter($kernel, fn (string $fragment): bool => str_contains($file, $fragment)) !== [];
            $found = [];

            foreach (str_ends_with($file, '.blade.php') ? self::bladeCode($file) : [[0, SourceFiles::parse($file)]] as [$offset, $ast]) {
                foreach ($isKernel ? $this->inKernel($ast) : $this->inModule($ast) as [$line, $message]) {
                    $found[$line + $offset] ??= $message;
                }
            }

            ksort($found);

            foreach ($found as $line => $message) {
                $violations[] = new Violation(SourceFiles::relative($file), $line, "{$message}; only Pricing does arithmetic on money");
            }
        }

        return $violations;
    }

    /**
     * @param  array<Node>  $ast
     * @return list<array{int, string}>
     */
    private function inKernel(array $ast): array
    {
        $found = [];

        foreach ((new NodeFinder)->findInstanceOf($ast, Expr::class) as $node) {
            $name = match (true) {
                $node instanceof Expr\FuncCall && $node->name instanceof Node\Name => strtolower($node->name->getLast()),
                ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) && $node->name instanceof Node\Identifier => $node->name->toLowerString(),
                default => null,
            };

            if ($name !== null && (in_array($name, self::DECIMAL_MULTIPLYING, true) || in_array($name, ['intdiv', 'fdiv', 'fmod'], true))) {
                $found[] = [$node->getStartLine(), "multiplies or divides with {$name}()"];
            } elseif (self::operator($node) !== null) {
                $found[] = [$node->getStartLine(), 'multiplies or divides with '.self::operator($node)];
            }
        }

        return $found;
    }

    /**
     * @param  array<Node>  $ast
     * @return list<array{int, string}>
     */
    private function inModule(array $ast): array
    {
        $found = [];
        $money = $this->moneyVariables($ast);

        foreach ((new NodeFinder)->findInstanceOf($ast, Node\Name::class) as $name) {
            foreach (self::DECIMAL_CLASSES as $prefix) {
                if (str_starts_with((string) SourceFiles::className($name), $prefix)) {
                    $found[] = [$name->getStartLine(), 'uses the decimal type '.SourceFiles::className($name)];
                }
            }
        }

        foreach ((new NodeFinder)->findInstanceOf($ast, Expr::class) as $node) {
            $operator = self::operator($node);

            if ($operator !== null) {
                $operands = $node instanceof AssignOp ? [$node->var, $node->expr] : ($node instanceof BinaryOp ? [$node->left, $node->right] : []);
                $name = $this->firstMoney($operands, $money, self::scopeOf($node));

                if ($name !== null) {
                    $found[] = [$node->getStartLine(), "does {$operator} on {$name}"];
                }
            } elseif ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
                $function = strtolower($node->name->getLast());

                if (preg_match('/^(bc(add|sub|mul|div|mod|divmod|pow|powmod|sqrt|comp|round|ceil|floor|scale)|gmp_\w+)$/', $function) === 1) {
                    $found[] = [$node->getStartLine(), "calls the decimal function {$function}()"];
                } elseif (in_array($function, self::DIVIDING_FUNCTIONS, true)) {
                    $name = $this->firstMoney($node->args, $money, self::scopeOf($node));

                    if ($name !== null) {
                        $found[] = [$node->getStartLine(), "calls {$function}() on {$name}"];
                    }
                }
            } elseif (($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall || $node instanceof Expr\NullsafeMethodCall)
                && $node->name instanceof Node\Identifier && in_array($node->name->toLowerString(), ['avg', 'average', 'median'], true)
                && ($node->args[0] ?? null) instanceof Node\Arg && $node->args[0]->value instanceof Node\Scalar\String_
                && self::isMoneyName($node->args[0]->value->value)) {
                $found[] = [$node->getStartLine(), "averages {$node->args[0]->value->value}"];
            }
        }

        return [...$found, ...$this->inSql($ast)];
    }

    private static function operator(Node $node): ?string
    {
        return match (true) {
            $node instanceof BinaryOp\Mul, $node instanceof AssignOp\Mul => '*',
            $node instanceof BinaryOp\Div, $node instanceof AssignOp\Div => '/',
            $node instanceof BinaryOp\Mod, $node instanceof AssignOp\Mod => '%',
            $node instanceof BinaryOp\Pow, $node instanceof AssignOp\Pow => '**',
            default => null,
        };
    }

    /**
     * Variables that hold money under a name that does not say so: typed
     * `Money`, or assigned from something that is money, by method.
     *
     * @param  array<Node>  $ast
     * @return array<int, array<string, true>> scope => variable names
     */
    private function moneyVariables(array $ast): array
    {
        $money = [];
        $finder = new NodeFinder;

        foreach ($finder->findInstanceOf($ast, Node\Param::class) as $param) {
            if (self::isMoneyType($param->type) && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $money[self::scopeOf($param)][$param->var->name] = true;

                if ($param->flags !== 0) {
                    $money[self::propertiesOf($param)][$param->var->name] = true;
                }
            }
        }

        foreach ($finder->findInstanceOf($ast, Node\Stmt\Property::class) as $property) {
            foreach (self::isMoneyType($property->type) ? $property->props : [] as $prop) {
                $money[self::propertiesOf($property)][$prop->name->toString()] = true;
            }
        }

        $bindings = $finder->find($ast, fn (Node $node): bool => $node instanceof Expr\Assign || $node instanceof Node\Stmt\Foreach_);

        do {
            $before = $money;

            foreach ($bindings as $binding) {
                $scope = self::scopeOf($binding);
                $target = $binding instanceof Node\Stmt\Foreach_ ? $binding->valueVar : ($binding instanceof Expr\Assign ? $binding->var : null);

                if ($target !== null && ($binding instanceof Node\Stmt\Foreach_ || $binding instanceof Expr\Assign)) {
                    foreach (self::boundToMoney($target, $this->isMoney($binding->expr, $money, $scope)) as $name) {
                        $money[$scope][$name] = true;
                    }
                }
            }
        } while ($money !== $before);

        return $money;
    }

    /**
     * The variables that take money when $target is given a value: itself, or
     * those inside `[$a, 'price' => $b]`, where a key can say money too.
     *
     * @return list<string>
     */
    private static function boundToMoney(Node $target, bool $isMoney): array
    {
        if ($target instanceof Expr\Variable) {
            return $isMoney && is_string($target->name) && ! self::isNotAnAmount($target->name) ? [$target->name] : [];
        }

        $names = [];

        foreach ($target instanceof Expr\List_ || $target instanceof Expr\Array_ ? $target->items : [] as $item) {
            if ($item !== null) {
                $key = $item->key instanceof Node\Scalar\String_ ? $item->key->value : null;
                array_push($names, ...self::boundToMoney($item->value, $key === null ? $isMoney : self::isMoneyName($key) || ($isMoney && ! self::isNotAnAmount($key))));
            }
        }

        return $names;
    }

    /** `Money`, `?Money`, or a union with Money in it. */
    private static function isMoneyType(?Node $type): bool
    {
        return match (true) {
            $type instanceof Node\NullableType => self::isMoneyType($type->type),
            $type instanceof Node\UnionType, $type instanceof Node\IntersectionType => array_filter($type->types, self::isMoneyType(...)) !== [],
            $type instanceof Node\Name => SourceFiles::className($type) === self::MONEY,
            default => false,
        };
    }

    /** The scope that stands for the properties of the class a node is in: below zero, so never a method's. */
    private static function propertiesOf(Node $node): int
    {
        for (; $node instanceof Node; $node = $node->getAttribute('parent')) {
            if ($node instanceof Node\Stmt\ClassLike) {
                return -1 - $node->getStartFilePos();
            }
        }

        return -1;
    }

    /**
     * Whether an expression's own value is money, not merely something worked out from it.
     *
     * @param  array<int, array<string, true>>  $money
     */
    private function isMoney(Node $node, array $money, int $scope): bool
    {
        return match (true) {
            $node instanceof Expr\Cast => $this->isMoney($node->expr, $money, $scope),
            $node instanceof Expr\UnaryMinus => $this->isMoney($node->expr, $money, $scope),
            $node instanceof BinaryOp\Coalesce, $node instanceof BinaryOp\Plus, $node instanceof BinaryOp\Minus => $this->isMoney($node->left, $money, $scope) || $this->isMoney($node->right, $money, $scope),
            $node instanceof Expr\Ternary => ($node->if !== null && $this->isMoney($node->if, $money, $scope)) || $this->isMoney($node->else, $money, $scope),
            $node instanceof Expr\StaticCall => SourceFiles::className($node->class) === self::MONEY,
            default => $this->moneyName($node, $money, $scope) !== null,
        };
    }

    /**
     * The name of the first money anywhere in these nodes.
     *
     * @param  array<Node>  $nodes
     * @param  array<int, array<string, true>>  $money
     */
    private function firstMoney(array $nodes, array $money, int $scope): ?string
    {
        foreach ($nodes as $node) {
            if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name && in_array(strtolower($node->name->getLast()), self::COUNTING_FUNCTIONS, true)) {
                continue;
            }

            if ($node instanceof Expr\StaticCall && SourceFiles::className($node->class) === self::MONEY) {
                return 'Money';
            }

            $name = $this->moneyName($node, $money, $scope);

            if ($name !== null) {
                return $name;
            }

            $children = [];

            foreach ($node->getSubNodeNames() as $part) {
                foreach (is_array($node->$part) ? $node->$part : [$node->$part] as $child) {
                    if ($child instanceof Node) {
                        $children[] = $child;
                    }
                }
            }

            $inside = $this->firstMoney($children, $money, $scope);

            if ($inside !== null) {
                return $inside;
            }
        }

        return null;
    }

    /**
     * How the code names this value, when that is money: "$costUsd", "->amount", "['price']", "::FEE".
     *
     * @param  array<int, array<string, true>>  $money
     */
    private function moneyName(Node $node, array $money, int $scope): ?string
    {
        if ($node instanceof Expr\Variable && is_string($node->name)) {
            return isset($money[$scope][$node->name]) || self::isMoneyName($node->name) ? '$'.$node->name : null;
        }

        $name = match (true) {
            $node instanceof Expr\PropertyFetch, $node instanceof Expr\NullsafePropertyFetch, $node instanceof Expr\StaticPropertyFetch,
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall, $node instanceof Expr\StaticCall,
            $node instanceof Expr\ClassConstFetch => $node->name instanceof Node\Identifier ? $node->name->toString() : null,
            $node instanceof Expr\ConstFetch => $node->name->getLast(),
            $node instanceof Expr\FuncCall && $node->name instanceof Node\Name => $node->name->getLast(),
            $node instanceof Expr\ArrayDimFetch && $node->dim instanceof Node\Scalar\String_ => $node->dim->value,
            default => null,
        };

        $isOwnProperty = (($node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch) && $node->var instanceof Expr\Variable && $node->var->name === 'this')
            || ($node instanceof Expr\StaticPropertyFetch && $node->class instanceof Node\Name && in_array($node->class->toLowerString(), ['self', 'static'], true));

        return $name !== null && (self::isMoneyName($name) || ($isOwnProperty && isset($money[self::propertiesOf($node)][$name]))) ? $name : null;
    }

    /** "costUsd", "unit_price", "MARGIN_FLOOR": one of its words says money, and its last word names no count. */
    private static function isMoneyName(string $name): bool
    {
        $words = self::words($name);

        if (self::isNotAnAmount($name)) {
            return false;
        }

        foreach ($words as $place => $word) {
            if (in_array($word, self::MONEY_WORDS, true) || ($word === 'total' && in_array($words[$place - 1] ?? '', self::TOTALS_OF, true))) {
                return true;
            }
        }

        return false;
    }

    private static function isNotAnAmount(string $name): bool
    {
        $words = self::words($name);

        return $words !== [] && in_array($words[count($words) - 1], self::NOT_AMOUNTS, true);
    }

    /**
     * @return list<string> the name's words in lower case, split at capitals, underscores, dots and digits
     */
    private static function words(string $name): array
    {
        $spaced = (string) preg_replace(['/([a-z\d])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'], '$1 $2', $name);

        return preg_split('/[^a-z]+/', strtolower($spaced), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** The method or function a node is in, by where it starts; 0 outside any. A closure belongs to the one around it. */
    private static function scopeOf(Node $node): int
    {
        for ($scope = 0; $node instanceof Node; $node = $node->getAttribute('parent')) {
            if ($node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Function_) {
                $scope = $node->getStartFilePos();
            }
        }

        return $scope;
    }

    /**
     * @param  array<Node>  $ast
     * @return list<array{int, string}>
     */
    private function inSql(array $ast): array
    {
        $found = [];

        foreach ((new NodeFinder)->find($ast, fn (Node $node): bool => $node instanceof Node\Scalar\String_ || $node instanceof Node\Scalar\InterpolatedString || $node instanceof BinaryOp\Concat) as $node) {
            $parent = $node->getAttribute('parent');

            // The whole of a joined text is read once, at its outermost.
            if ($parent instanceof BinaryOp\Concat || $parent instanceof Node\Scalar\InterpolatedString) {
                continue;
            }

            $sql = self::textOf($node);

            if (preg_match(self::SQL_VERB, $sql) !== 1 && ! self::isRawSql($node)) {
                continue;
            }

            foreach (self::sqlArithmetic($sql) as [$line, $what]) {
                $found[] = [$node->getStartLine() + $line + (self::isHeredoc($node) ? 1 : 0), "does {$what} in SQL"];
            }
        }

        return $found;
    }

    /** Whether the text is given to a method that takes SQL, or to `new Expression`. */
    private static function isRawSql(Node $node): bool
    {
        for ($parent = $node->getAttribute('parent'); $parent instanceof Node; $parent = $parent->getAttribute('parent')) {
            if (($parent instanceof Expr\MethodCall || $parent instanceof Expr\StaticCall || $parent instanceof Expr\NullsafeMethodCall) && $parent->name instanceof Node\Identifier) {
                return in_array($parent->name->toLowerString(), self::RAW_METHODS, true);
            }

            if ($parent instanceof Expr\New_) {
                return str_ends_with((string) SourceFiles::className($parent->class), '\\Expression');
            }

            if ($parent instanceof Node\Stmt) {
                return false;
            }
        }

        return false;
    }

    private static function isHeredoc(Node $node): bool
    {
        return in_array($node->getAttribute('kind'), [Node\Scalar\String_::KIND_HEREDOC, Node\Scalar\String_::KIND_NOWDOC], true);
    }

    /** The text as written, with each PHP value in it standing as its name, so `{$price}` is still seen. */
    private static function textOf(Node $node): string
    {
        return match (true) {
            $node instanceof Node\Scalar\String_, $node instanceof Node\InterpolatedStringPart => $node->value,
            $node instanceof Node\Scalar\InterpolatedString => implode('', array_map(self::textOf(...), $node->parts)),
            $node instanceof BinaryOp\Concat => self::textOf($node->left).self::textOf($node->right),
            $node instanceof Expr\Variable && is_string($node->name) => $node->name,
            $node instanceof Expr\PropertyFetch && $node->name instanceof Node\Identifier => $node->name->toString(),
            default => 'x',
        };
    }

    /**
     * @return list<array{int, string}> lines into the text, and what is done there
     */
    private static function sqlArithmetic(string $sql): array
    {
        $found = [];
        // Quoted text and comments are blanked, keeping the lines. "count(*)", "select *" and "t.*" are not arithmetic.
        $blank = fn (array $match): string => (string) preg_replace('/[^\n]/', ' ', $match[0]);
        $sql = (string) preg_replace_callback(["/'(?:[^']|'')*'/", '/--[^\n]*/', '#/\*.*?\*/#s'], $blank, $sql);
        $sql = (string) preg_replace(['/\(\s*\*\s*\)/', '/\.\*/', '/\b(select|distinct|returning|all)(\s+)\*/i'], ['()', '. ', '$1$2 '], $sql);

        // One expression at a time: between commas, semicolons and the words that end one.
        $pieces = preg_split('/[,;]|\b(?:select|from|where|and|or|set|as|when|then|else|end|on|by|having|values|check|in|like|ilike|between|returning|limit)\b/i', $sql, -1, PREG_SPLIT_OFFSET_CAPTURE) ?: [];

        foreach ($pieces as [$piece, $offset]) {
            preg_match_all('/[a-z_][a-z0-9_]*/i', $piece, $names, PREG_OFFSET_CAPTURE);
            $money = array_values(array_filter($names[0], fn (array $name): bool => self::isMoneyName($name[0])));

            if ($money === [] || preg_match('#[*/%]|\b(?:div|mod|power|avg|round|ceil|floor|trunc|numeric_mul|numeric_div)\s*\(#i', $piece, $operation, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            $found[] = [substr_count($sql, "\n", 0, $offset + $operation[0][1]), rtrim($operation[0][0], " (\t\n")." on {$money[0][0]}"];
        }

        return [...$found, ...self::sqlOperands($sql)];
    }

    /**
     * Arithmetic whose money is inside a function call, brackets or a CASE:
     * each operator's own two operands, and each dividing function's arguments.
     *
     * @return list<array{int, string}>
     */
    private static function sqlOperands(string $sql): array
    {
        preg_match_all('/::|->>?|"?[a-z_][\w$]*"?(?:\."?[a-z_][\w$]*"?)*|\d+(?:\.\d+)?|\S/i', $sql, $matches, PREG_OFFSET_CAPTURE);
        $tokens = array_map(fn (array $match): string => strtolower(str_replace('"', '', $match[0])), $matches[0]);
        $found = [];

        foreach ($tokens as $at => $token) {
            $money = match (true) {
                in_array($token, ['*', '/', '%'], true) => self::sqlMoney(self::sqlBefore($tokens, $at)) ?? self::sqlMoney(self::sqlAfter($tokens, $at)),
                in_array($token, self::SQL_DIVIDING, true) && ($tokens[$at + 1] ?? '') === '(' => self::sqlMoney(array_slice($tokens, $at + 1, self::sqlClose($tokens, $at + 1) - $at)),
                default => null,
            };

            if ($money !== null) {
                $found[] = [substr_count($sql, "\n", 0, $matches[0][$at][1]), "{$token} on {$money}"];
            }
        }

        return $found;
    }

    /**
     * The money an SQL expression's value is worked out from; null when there
     * is none, or when its value is a count or a yes or no.
     *
     * @param  list<string>  $tokens
     */
    private static function sqlMoney(array $tokens): ?string
    {
        $money = null;

        for ($at = 0; $at < count($tokens); $at++) {
            $token = $tokens[$at];
            $isCall = ($tokens[$at + 1] ?? '') === '(';

            if ($token === 'case') {
                $end = self::sqlClose($tokens, $at);
                $money ??= self::sqlCaseMoney(array_slice($tokens, $at + 1, $end - $at - 1));
                $at = $end;
            } elseif ($isCall && in_array($token, [...self::SQL_COUNTING, 'filter', 'over'], true)) {
                $at = self::sqlClose($tokens, $at + 1);
            } elseif ($token === '(') {
                $end = self::sqlClose($tokens, $at);
                $money ??= self::sqlArgumentMoney(array_slice($tokens, $at + 1, $end - $at - 1));
                $at = $end;
            } elseif (in_array($token, self::SQL_NOT_A_VALUE, true)) {
                return null;
            } elseif (preg_match('/^[a-z_]/', $token) === 1 && self::isMoneyName($token)) {
                $money ??= $token;
            }
        }

        return $money;
    }

    /**
     * Inside brackets: each argument, or a subquery's selected values.
     *
     * @param  list<string>  $tokens
     */
    private static function sqlArgumentMoney(array $tokens): ?string
    {
        if (($tokens[0] ?? '') === 'select') {
            $tokens = self::sqlSplit(array_slice($tokens, 1), ['from'])[0];
        }

        foreach (self::sqlSplit($tokens, [',']) as $argument) {
            // "price as numeric": what follows "as" is a type or a name.
            $money = self::sqlMoney(self::sqlSplit($argument, ['as'])[0]);

            if ($money !== null) {
                return $money;
            }
        }

        return null;
    }

    /**
     * What a CASE gives, after THEN and ELSE; its conditions decide, and are not its value.
     *
     * @param  list<string>  $tokens
     */
    private static function sqlCaseMoney(array $tokens): ?string
    {
        foreach (array_slice(self::sqlSplit($tokens, ['then', 'else']), 1) as $result) {
            $money = self::sqlMoney(self::sqlSplit($result, ['when'])[0]);

            if ($money !== null) {
                return $money;
            }
        }

        return null;
    }

    /**
     * Splits at words outside any bracket or inner CASE.
     *
     * @param  list<string>  $tokens
     * @param  list<string>  $at
     * @return non-empty-list<list<string>>
     */
    private static function sqlSplit(array $tokens, array $at): array
    {
        $parts = [];
        $part = [];
        $depth = 0;

        foreach ($tokens as $token) {
            if ($depth === 0 && in_array($token, $at, true)) {
                $parts[] = $part;
                $part = [];

                continue;
            }

            $depth += in_array($token, ['(', 'case'], true) ? 1 : (in_array($token, [')', 'end'], true) ? -1 : 0);
            $part[] = $token;
        }

        return [...$parts, $part];
    }

    /**
     * Where the bracket or CASE opened at $open closes; the last token when it does not.
     *
     * @param  list<string>  $tokens
     */
    private static function sqlClose(array $tokens, int $open): int
    {
        for ($at = $open, $depth = 0; $at < count($tokens); $at++) {
            $depth += in_array($tokens[$at], ['(', 'case'], true) ? 1 : (in_array($tokens[$at], [')', 'end'], true) ? -1 : 0);

            if ($depth === 0) {
                return $at;
            }
        }

        return count($tokens) - 1;
    }

    /**
     * The operand that ends just before $operator: a name, a call, brackets or a CASE, with its cast.
     *
     * @param  list<string>  $tokens
     * @return list<string>
     */
    private static function sqlBefore(array $tokens, int $operator): array
    {
        $start = $operator - 1;

        while ($start >= 0) {
            if (in_array($tokens[$start], [')', 'end'], true)) {
                for ($depth = 0; $start >= 0; $start--) {
                    $depth += in_array($tokens[$start], [')', 'end'], true) ? 1 : (in_array($tokens[$start], ['(', 'case'], true) ? -1 : 0);

                    if ($depth === 0) {
                        break;
                    }
                }

                // The name of the function called, or of the type cast to.
                if (($tokens[$start] ?? '') === '(' && preg_match('/^[a-z_]/', $tokens[$start - 1] ?? '') === 1 && ! in_array($tokens[$start - 1], self::SQL_NOT_A_VALUE, true)) {
                    $start--;
                }
            }

            // "sum(price) filter (…)", "price::numeric": the value is further left.
            if (in_array($tokens[$start] ?? '', ['filter', 'over'], true)) {
                $start--;
            } elseif (($tokens[$start - 1] ?? '') === '::') {
                $start -= 2;
            } else {
                break;
            }
        }

        $start = max(0, $start);

        return array_slice($tokens, $start, $operator - $start);
    }

    /**
     * The operand that starts just after $operator.
     *
     * @param  list<string>  $tokens
     * @return list<string>
     */
    private static function sqlAfter(array $tokens, int $operator): array
    {
        $start = $operator + 1;

        while (in_array($tokens[$start] ?? '', ['-', '+'], true)) {
            $start++;
        }

        $end = ($tokens[$start] ?? '') !== '(' && ($tokens[$start + 1] ?? '') === '(' ? $start + 1 : $start;

        return array_slice($tokens, $start, (in_array($tokens[$end] ?? '', ['(', 'case'], true) ? self::sqlClose($tokens, $end) : $end) - $start + 1);
    }

    /**
     * The PHP in a Blade template, piece by piece: echoes, directives, `@php`
     * blocks and bound attributes, each with the lines before it. A piece that
     * is not whole PHP on its own is skipped.
     *
     * @return list<array{int, array<Node>}>
     */
    private static function bladeCode(string $file): array
    {
        $blade = (string) file_get_contents($file);
        $blade = (string) preg_replace_callback('/\{\{--.*?--\}\}/s', fn (array $match): string => (string) preg_replace('/[^\n]/', ' ', $match[0]), $blade);
        $pieces = [];
        $patterns = [
            '/\{\{\{?(.*?)\}\}/s',
            '/\{!!(.*?)!!\}/s',
            '/@php\b(?!\s*\()(.*?)@endphp/s',
            '/<\?(?:php|=)(.*?)(?:\?>|\z)/s',
            '/@\w+\s*\(((?:[^()]++|(\((?:[^()]++|(?2))*+\)))*+)\)/s',
            '/\s:{1,2}[\w.:-]+="([^"]*)"/s',
            "/\s:{1,2}[\w.:-]+='([^']*)'/s",
        ];

        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $blade, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[1] as [$code, $offset]) {
                $ast = self::parsePiece($code);

                if ($ast !== null) {
                    $pieces[] = [substr_count($blade, "\n", 0, max(0, $offset)), $ast];
                }
            }
        }

        return $pieces;
    }

    /**
     * @return array<Node>|null
     */
    private static function parsePiece(string $code): ?array
    {
        // As statements, then as a directive's arguments, then as a @foreach's.
        foreach (["{$code};", "[{$code}];", "foreach ({$code}) {}"] as $php) {
            try {
                return SourceFiles::parseCode('<?php '.$php);
            } catch (Error) {
                continue;
            }
        }

        return null;
    }
}
