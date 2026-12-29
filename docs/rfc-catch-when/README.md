# PHP RFC: Conditional catch clauses (catch ... when)

- Version: 0.1
- Date: 2026-12-29
- Author: Alexander Gerasimov (GitHub: xl32)
- Status: Draft
- Implementation: <https://github.com/xl32/php-src/pull/1> (prototype)
- Pre-RFC discussion: <https://news-web.php.net/php.internals/133555>
- Discussion thread: tbd
- Voting thread: tbd

## Introduction

A `catch` clause can select an exception by class, but not by anything else. When the class is too coarse, code has to catch too much, test a condition, and rethrow. This RFC adds an optional condition to the clause itself.

``` php
try {
    $users->insert($user);
} catch (PDOException $e) when ($e->getCode() === '23505') {
    throw new EmailAlreadyRegistered($user->email, previous: $e);
}
```

Today the same code is written as:

``` php
try {
    $users->insert($user);
} catch (PDOException $e) {
    if ($e->getCode() !== '23505') {
        throw $e;
    }
    throw new EmailAlreadyRegistered($user->email, previous: $e);
}
```

The class is often too coarse for reasons the caller cannot change: `PDOException` carries an SQLSTATE, HTTP clients carry a status code, and database, cache and cloud drivers put an error code on one exception class.

In Laravel, `findOrFail()` throws `ModelNotFoundException` for every model. The application cannot use its own exception classes here, because the framework throws:

``` php
try {
    // calls findOrFail() on User, Product and Coupon inside
    $order = $checkout->place($userId, $productId, $couponId);
} catch (ModelNotFoundException $e) when ($e->getModel() === Coupon::class) {
    return back()->withErrors(['coupon' => 'This coupon no longer exists.']);
} catch (ModelNotFoundException $e) when ($e->getModel() === Product::class) {
    return back()->withErrors(['product' => 'This product is no longer available.']);
}
// a missing User is not caught here and still results in a 404
```

## Use in existing code

The 1,000 most popular Packagist packages were scanned with nikic/php-parser (999 could be downloaded). Tests, fixtures and bundled vendor code were ignored, and duplicates caused by split repositories were removed.

- **441 of 12,322 catch clauses (3.6%), in 149 packages,** filter by hand. They either start with `if (...) { throw $e; }`, or consist of one `if` whose other path is `throw $e;`.
- They occur in Laravel, Symfony, Composer, Doctrine ORM, Drupal, Yii, Guzzle, Twig and the MongoDB library, among others.
- In 13 of them another `catch` clause follows in the same `try`. The rethrow skips it, so the handling has to be repeated or nested.

Three examples, shortened:

``` php
// symfony/http-foundation, PdoSessionHandler
} catch (\PDOException $e) {
    if (str_starts_with($e->getCode(), '23')) {
        $this->rollback();
        $this->beginTransaction();
        continue;
    }

    throw $e;
}

// mongodb/mongodb, DropCollection
} catch (CommandException $e) {
    if ($e->getCode() === self::ERROR_CODE_NAMESPACE_NOT_FOUND) {
        return;
    }

    throw $e;
}

// yiisoft/yii2, di\Instance: the same filter, written twice
} catch (\Exception $e) {
    if ($this->optional) {
        return null;
    }
    throw $e;
} catch (\Throwable $e) {
    if ($this->optional) {
        return null;
    }
    throw $e;
}
```

The scan only counts these exact shapes, so it is a lower bound. The scripts are linked under References.

## Proposal

### Syntax

    catch ( ClassName [ | ClassName ]* [ $variable ] ) [ when ( expression ) ] { statements }

- The guard is optional, and the parentheses around it are required.
- It works with multi-catch and with non-capturing catches: `catch (Foo|Bar) when ($retry)`.
- `when` is a contextual keyword. It is not reserved and is only recognised directly after the closing parenthesis of a `catch`. Like other keywords it is case-insensitive.

### Semantics

Clauses are tried from top to bottom. For each clause:

1.  If the class does not match, the next clause is tried. The guard is not evaluated.
2.  If the class matches, the exception is assigned to the variable, if there is one.
3.  The guard is evaluated and converted to bool by the usual rules.
4.  If it is true, the body runs and no other clause is considered.
5.  If it is false, the next clause *of the same try* is tried with the same exception.

If no clause accepts the exception, it continues to propagate as if no class had matched: `finally` runs, and the exception object, its trace and its `previous` are unchanged.

``` php
<?php

class ApiException extends Exception {}

function call(int $status): string {
    try {
        throw new ApiException("HTTP $status", $status);
    } catch (ApiException $e) when ($e->getCode() === 404) {
        return 'not found';
    } catch (ApiException $e) when ($e->getCode() >= 500) {
        return 'retry later';
    } catch (ApiException $e) {
        return 'failed: ' . $e->getMessage();
    }
}

echo call(404), "\n"; // not found
echo call(503), "\n"; // retry later
echo call(400), "\n"; // failed: HTTP 400
```

With `if` and `throw $e` the third clause could never be reached from the first two. The whole dispatch would have to move into one `catch` body.

### The variable after a false guard

The variable is assigned before the guard runs, because the guard needs it. It is not restored if the guard is false. This follows from function scope in PHP and matches `foreach` and assignments inside conditions.

``` php
<?php

try {
    throw new Exception('x');
} catch (Exception $a) when (false) {
} catch (Exception $b) {
    var_dump($a === $b); // bool(true)
}
```

### Exceptions thrown by a guard

An exception thrown while a guard is evaluated replaces the one in flight and leaves the `try` statement. Other clauses of the same `try` do not see it, just as they do not see exceptions thrown from a `catch` body. The original exception is appended to its `previous` chain, which is what already happens when a `finally` block throws.

``` php
<?php

try {
    try {
        throw new Exception('original');
    } catch (Exception $e) when (throw new LogicException('bug in guard')) {
    } catch (LogicException $e) {
        echo "not reached\n";
    }
} catch (LogicException $e) {
    echo $e->getMessage(), ' <- ', $e->getPrevious()->getMessage(), "\n";
    // bug in guard <- original
}
```

C# swallows such exceptions and treats the guard as false. That hides bugs, so it is not proposed here.

### When guards run

Guards run when the exception reaches the `try` statement, after `finally` blocks of inner calls have been executed. C# evaluates its filters before unwinding the stack; PHP has no such phase and this RFC does not add one. The main reason for it in C#, keeping the original stack for debugging, does not apply: PHP records the trace when the exception is created.

## Problems with if and throw

- `throw $e` leaves the whole `try`, so a more general clause below cannot act as the fallback.
- With a guard, the condition is next to the class. Readers and static analysers do not have to work it out from the control flow in the body.
- If the final `throw $e` is left out, every other error of that class is silently swallowed. With a guard, not handling is the default.

Rethrowing in PHP does *not* lose the trace, so that is not an argument for this RFC.

## Other languages

| Language     | Syntax                                 |
|--------------|----------------------------------------|
| C#           | `catch (E e) when (cond)`              |
| Visual Basic | `Catch e As E When cond`               |
| F#, OCaml    | `with \| pattern when cond -> ...`      |
| Erlang       | `catch Class:Reason when Guard -> ...` |
| Scala        | `case e: E if cond => ...`             |
| Swift        | `catch let e as E where cond`          |

## Backward Incompatible Changes

None for PHP code. An identifier after `catch (...)` is a syntax error today, and `when` stays available for functions, methods, classes, constants and namespaces. The scanned packages define 47 functions or methods called `when()`, including Laravel's.

## Proposed PHP Version(s)

Next PHP 8.x (8.7).

## RFC Impact

### To the Ecosystem

Parsers, IDEs, formatters and static analysers need to support the new syntax. Analysers must not treat a guarded clause as catching everything of its class. They can use the guard to narrow types in the body, as they do for `if`. The tokenizer needs no new token: `when` is a `T_STRING`.

### To Existing Extensions

`ZEND_AST_CATCH` gets a fourth child, which is `NULL` without a guard, so its numeric value changes. There is one new opcode. Extensions that read the AST or handle every opcode need a small update.

### To Opcache and JIT

Both are supported by the prototype. Clauses without a guard compile to the same opcodes as before.

### To SAPIs

None.

## Open Issues

1.  Should the keyword be `when` or `if`? `if` is already reserved, but `catch (E $e) if (...) { ... }` looks like a catch without a body followed by an ordinary `if`, and it is what a forgotten pair of braces looks like. The RFC therefore proposes `when`.

## Future Scope

- If [pattern matching](https://wiki.php.net/rfc/pattern-matching) is accepted, it works in guards without extra rules: `when ($e is ApiException{code: 404})`. Neither RFC depends on the other.
- Guards on `match` arms could use the same keyword.

## Voting Choices

Primary vote requiring a 2/3 majority to accept the RFC:

Implement conditional catch clauses as outlined in the RFC?

- Yes
- No
- Abstain

## Patches and Tests

A prototype with tests exists: <https://github.com/xl32/php-src/pull/1>. `ZEND_CATCH` keeps the exception in a temporary while the guard runs. If the guard is false, the new opcode `ZEND_UNCATCH` puts it back in flight and jumps to the next clause.

Known gap in the prototype: if the catch variable is a reference to a typed `string` property, weak mode converts the exception to a string instead of throwing a `TypeError` as an unguarded clause does. This has to be fixed before merging.

## References

- Scan scripts: <https://github.com/xl32/php-src/tree/catch-when/docs/rfc-catch-when/scan>
- C#: <https://learn.microsoft.com/en-us/dotnet/csharp/language-reference/keywords/when>
- Multi-catch: <https://wiki.php.net/rfc/multiple-catch>
- Non-capturing catches: <https://wiki.php.net/rfc/non-capturing_catches>
- Earlier request to exclude classes from a catch: <https://github.com/php/php-src/issues/11228>

## Rejected Features

- Reserving `when`: breaks existing code for no benefit.
- Treating an exception in a guard as false: hides bugs, see above.
- Excluding classes (`catch (A & !B $e)`): covered by `when (!$e instanceof B)`.

## Changelog

- 0.1: initial version
