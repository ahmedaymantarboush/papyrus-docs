# Responses the application changes after the handler

A controller's `return` is not always what the client receives. Laravel gives
several places to change a response on the way out, and papyrus reads them so
the documented response says what happens to it instead of describing a body
that never leaves the application.

## What papyrus reads

### Middleware on the route

For every middleware class that lives in your application (not in `vendor/`),
papyrus reads `handle()`, or `__invoke()` for an invokable middleware:

| Code in `handle()` | What the docs get |
|---|---|
| `return response()->json([...], 451)`, `abort(451)`, `new JsonResponse(..., 451)` | the code, as evidence, with the class that answers it before the controller |
| `$response->setStatusCode(203)` / `setStatus(203)` | the code, as evidence, with the class that sets it |
| `$response->setStatusCode(config('api.status'))` | a recorded mutation with no code: papyrus does not invent a number it cannot resolve |
| `$response->setData(...)`, `setContent(...)`, `setJson(...)` | a recorded mutation: the body is rewritten after the controller |
| `response()->json(['data' => $response->getData(true), ...])` | a recorded envelope: the body is the payload inside `data` |

Framework middleware is not read from source. Its behaviour is known by name
(`ThrottleRequests` is 429, `Authenticate` is 401, and so on) and that is what
papyrus documents.

### The exception handler

| Registration | What the docs get |
|---|---|
| `$exceptions->renderable(fn (FooException $e) => response()->json([...], 409))` | 409 for routes that can throw `FooException` |
| `$exceptions->map(FooException::class, 402)` | 402 for routes that can throw `FooException` |
| `$exceptions->render(fn (FooException $e) => ...)` | the literal status in the closure |
| `$exceptions->respond(fn (Response $r, Throwable $e) => ...)` with `if ($e instanceof FooException) { ... }` | 402 for routes that can throw `FooException`, and a note that every exception response passes through the hook |
| `Handler::render()` overriding `if ($e instanceof FooException) { return response()->json([...], 410); }`, `match (true) { $e instanceof FooException => ... }`, or `$e instanceof FooException ? response()->json([...], 410) : parent::render(...)` | 410 for routes that can throw `FooException` |
| `Handler::prepareResponse()` / `Handler::respond()` overriding `setStatusCode(...)`, `setData(...)` and friends | a note on the error responses that they are rewritten, plus the status when it is a literal |

A handler mapping only counts for a route that can actually raise the
exception: a direct `throw`, or one hop into an application class the method
calls.

## Where it shows up

- **Evidence** on the response, with the class and the file:line that produced
  it (`source: middleware`, `source: handler`).
- **`responseMutations`** on the route payload, one entry per place that
  changes a response: `{by, kind, detail, location, code?, envelopeKey?}`,
  where `kind` is `status`, `body`, `envelope` or `transformer`.
- **`envelope`** on the response that is wrapped: `{key, by}`. The schema below
  it is the payload inside that key, and the UI and the OpenAPI description say
  so.
- **`mutatedBy`** on a response whose body is rewritten: the classes that
  rewrite it.
- The docs UI shows a **Changed after the handler** panel above the responses,
  and repeats the note on the response it affects.

## What it cannot see

- **A status computed at runtime.** `setStatusCode($this->statusFor($user))` or
  a value from the database is recorded as an unresolved mutation, not as a
  code. Papyrus will not guess the number.
- **The new shape of a rewritten body.** When a middleware replaces the body,
  the docs say the body is rewritten; they do not pretend to know the new
  fields. An envelope with a literal key is the exception: the key is known and
  the inner payload is documented as such.
- **Closures as middleware.** `->middleware(function ($request, $next) {...})`
  has no class to read.
- **Middleware added from a package's service provider at runtime.** Only what
  the route's own stack resolves to is read.
- **Conditional wrapping with a dynamic key**, such as
  `$response->setData([$key => ...])`.
- **Response macros and terminable middleware.** A macro that changes the
  response, and a `terminate()` that runs after the response was sent, are not
  read.
- **Laravel's own resource wrapper.** A single `JsonResource` is serialized
  inside a `data` key unless the resource sets `$wrap = null`. Papyrus
  documents the payload `toArray()` returns; it does not yet add that wrapper,
  so the served body has one more level than the documented one.
