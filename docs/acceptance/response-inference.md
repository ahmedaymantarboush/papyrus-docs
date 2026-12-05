# Acceptance evidence: response and status inference

This is the evidence for the response-inference work on `feature/response-inference`. Each claim below pairs a screenshot of the docs UI with the exact fragment of the exported OpenAPI document that backs it.

## Environment

- A fresh Laravel 13.45 application (not the package's test suite), sqlite database, real Eloquent models, migrations, API Resources, FormRequests, controllers, route middleware and a `bootstrap/app.php` `withExceptions` closure.
- The package is installed into it from this branch through a path repository, so the code under test is this branch's code.
- Scan time for the whole app: about 105 ms for 15 documented routes.
- Reproduce: `php artisan papyrus:export --type=openapi` in the demo app, then compare against the fragments below.

The exports used here are committed alongside this file as `openapi.json`, `postman.json` and `schema.json` in the demo app, and the fragments are quoted verbatim from `openapi.json`.

## 1. DELETE answers 204 with no body

![Delete a user, 204 selected, No Content panel](images/01-delete-204-no-content.png)

The screenshot shows DELETE /api/users/{user} with two status tabs, 204 and 404, and 204 selected. The response panel is the "No Content" state with a check mark and no schema or example, which is the content-type fix: the endpoint is not described as returning JSON.

Exported OpenAPI:

```json
"204": {
  "description": "No Content",
  "x-papyrus-confidence": "literal"
}
```

The 204 has no `content` block at all. The 404 next to it comes from route-model binding on the `{user}` parameter, not from a blanket rule.

## 2. POST /api/users answers 201, 403 and 422, and the 403 is a real authorization

![Create a user, tabs 201 403 422](images/02-post-users-201-403-422.png)

The screenshot shows the three status tabs. 201 is selected and its body is the resolved `UserResource` shape, including the nested `posts` array and the conditional fields.

Exported OpenAPI, the status set:

```json
["201", "403", "422"]
```

and the 403 itself:

```json
"403": {
  "description": "Forbidden",
  "content": {
    "application/json": {
      "schema": {
        "type": "object",
        "properties": { "message": { "type": "string" } },
        "required": ["message"]
      },
      "example": { "message": "string" }
    }
  },
  "x-papyrus-confidence": "convention"
}
```

The 403 is attributed in the scan to the FormRequest, not to the HTTP method. From the same scan (`schema.json`, responses for POST api/users):

```
403 conf=convention  evidence: formrequest:StoreUserRequest::authorize() can deny
422 conf=convention  evidence: formrequest:StoreUserRequest rejects invalid input with 422
201 conf=literal     evidence: response()->json(..., 201)
```

`StoreUserRequest::authorize()` returns `$this->user()?->is_admin === true`, so it can actually deny. That is what makes the 403 evidence rather than a guess: an `authorize()` that always returns `true` produces no 403 at all, which is covered by a test (`authorize() that always allows contributes no 403`).

What the screenshot does not show: the attribution text. The UI shows the status and its body, not the evidence line. The evidence is in the exported JSON quoted above.

## 3. GET /api/orders answers 429 from the throttle middleware

![List orders, tabs 200 429](images/03-orders-429-throttle.png)

The route carries `throttle:60,1`. The 429 tab is selected and shows the `message` body.

Exported OpenAPI:

```json
"429": {
  "description": "Too Many Requests",
  "content": {
    "application/json": {
      "schema": {
        "type": "object",
        "properties": { "message": { "type": "string" } },
        "required": ["message"]
      },
      "example": { "message": "string" }
    }
  },
  "x-papyrus-confidence": "resolved"
}
```

The confidence is `resolved`: the middleware alias was expanded to `ThrottleRequests` and the class is what maps to 429. A test covers the parameter case separately (`a throttle middleware contributes 429`).

## 4. GET /api/reports/build answers 409 from the application's exception handler

![Build the report, tabs 200 409](images/04-reports-build-409-handler.png)

The controller throws `ReportNotReadyException`, and `bootstrap/app.php` registers a `withExceptions` `renderable` closure for it that returns 409.

Exported OpenAPI:

```json
"409": {
  "description": "Conflict",
  "content": {
    "application/json": {
      "schema": {
        "type": "object",
        "properties": { "message": { "type": "string" } },
        "required": ["message"]
      },
      "example": { "message": "string" }
    }
  },
  "x-papyrus-confidence": "resolved"
}
```

This one is the whole point of reading the handler: the status appears nowhere in the controller, only in the closure that renders the exception.

## 5. GET /api/invoices/{invoice} answers 202 because the docblock overrides inference

![Invoice summary, tabs 200 202, 202 selected](images/05-invoices-202-docblock-override.png)

Both tabs are visible, so the inferred set is still there underneath the override. The description shown is the one written in the docblock.

Exported OpenAPI, the status set:

```json
["200", "202"]
```

and the 202:

```json
"202": {
  "description": "Response (not inferred: the docblock documents the status but not a body)",
  "x-papyrus-confidence": "literal",
  "x-papyrus-inferred": false
}
```

The override tag is `@papyrus-status 202`. It beats the inferred 200 without deleting it, and because the docblock names a status but no body, the export says so instead of inventing a shape.

## 6. A single resource is documented under the data key, and its shape comes from the model and the migration

![Show a user, 200 schema wrapped in data with optional and conditional fields](images/06-users-show-shape-optional-fields.png)

The schema table shows `data OBJECT` as required, and inside it `id NUMBER`, `name TEXT`, `email TEXT`, `is_admin BOOLEAN` as required, `nickname TEXT nullable` with the description "Only when whenHas('nickname')", and `settings ARRAY` with "Only when when($this->is_admin)".

The `data` row is the wrapper, not a field of the resource: Laravel answers a controller that returns `new UserResource($user)` with the resource under `JsonResource::$wrap`, which defaults to `data`, so the documented body has that key. A resource that sets `$wrap = null` is documented flat instead; tests cover both cases.

Exported OpenAPI, the 200 response body:

```json
"200": {
  "content": {
    "application/json": {
      "schema": {
        "type": "object",
        "properties": {
          "data": { "$ref": "#/components/schemas/UserResource" }
        },
        "required": ["data"]
      }
    }
  }
}
```

and the `UserResource` component that `data` points at:

```json
"required": ["id", "name", "email", "is_admin", "created_at"]
```

```json
"nickname": { "type": "string", "nullable": true, "description": "Only when whenHas('nickname')" }
```

```json
"posts": {
  "type": "array",
  "items": { "$ref": "#/components/schemas/PostResource" },
  "description": "Only when whenLoaded('posts')"
}
```

The types come from the migration columns and the model casts, the required list is the set of unconditional fields, and every conditional field carries the condition that gates it. `id` is an integer because the migration's `$table->id()` is read as an implicit column, and `created_at` is there for the same reason. `nickname` is nullable because the migration column is.

## What this evidence cannot show

- The screenshots show the UI against one application. They do not show other frameworks' conventions, and they do not show what the tool does with a codebase it has never seen.
- The evidence attribution lines (for example `formrequest:StoreUserRequest::authorize() can deny`) live in the scan output, not in the UI. They are quoted above from `schema.json`; the screenshots alone would not prove the source of a code.
- A screenshot proves what one route shows at one moment. Behaviour that depends on running the app (a 403 that depends on the current user, a 429 that depends on request volume) is described, not exercised: the docs describe what the code can answer with, and the demo app was not driven through those paths.
- The Postman collection and the OpenAPI document are generated from the same scan, so they are not independent confirmations of each other.

## 7. The docs say where the documentation came from

![Show a user, Documentation source: docblock](images/07-doc-source-attribution.png)

Each endpoint now names its documentation source. When that source is Doxygen, the same panel carries the Doxyfile ALIASES snippet, because without them the Papyrus directives never reach the XML.

Exported scan, for a method documented by Doxygen:

```json
{
  "docSource": "doxygen",
  "doxygenAliases": "ALIASES += papyrus-status{1}=\"\\\\papyrus-status \\\\1\"\nALIASES += papyrus-response{1}=\"\\\\papyrus-response \\\\1\"\n..."
}
```

and for a method documented by its docblock:

```json
{ "docSource": "docblock", "doxygenAliases": null }
```

The screenshot shows the docblock case in the demo app, which has no Doxygen XML configured; the Doxygen case is covered by tests (`DocSource` renders the alias lines, and the scan marks the route as `doxygen`).
