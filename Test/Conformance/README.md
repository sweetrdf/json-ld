# Conformance tests (official W3C test suites)

`OfficialTestSuiteTest` runs every test of the official W3C JSON-LD test suites
in `Test/Fixtures/w3c/` (json-ld-api, json-ld-framing, json-ld-streaming)
against this library.

```sh
vendor/bin/phpunit --group w3c            # only the W3C suites
vendor/bin/phpunit --exclude-group w3c    # everything else
```

## Files

| File | Purpose |
|---|---|
| `OfficialTestSuiteTest.php` | Reads the manifests and runs each test according to its type (expand, compact, flatten, frame, toRdf, fromRdf, remote document, HTML) |
| `known-failures.json` | Tests which currently fail, with a category (see below) |
| `router.php` | Router for PHP's built-in web server; serves `Test/Fixtures/w3c/` under the paths of `https://w3c.github.io/` and emulates the HTTP behaviour (status, redirects, `Link` headers, content type) given in the test options |
| `DocumentLoader.php` | Redirects requests for `https://w3c.github.io/` to that local web server, using the library's real `FileGetContentsLoader`; refuses every other URL, so the tests never access the network |
| `JsonLdComparator.php` | "JSON-LD object comparison" as defined by the test suite: arrays are unordered (except `@list`), language tags are compared in lowercase |
| `RdfDatasetComparator.php` | RDF dataset isomorphism (equality up to blank node labels) for toRdf tests; independent of the library's N-Quads parser |

The web server is started on port 8091; set `JSONLD_W3C_PORT` to use another one.

The options of a test are passed to the library. Where the library's default
differs from the JSON-LD API's default for backward compatibility, the runner
sets the API's default unless the test sets the option itself:
`compactToRelative` is `true` (the library's default compacts IRIs relative to
the `base` option only, not to the document URL).

## Known failures

Every test is run. A test listed in `known-failures.json` is reported as
*incomplete* while it fails. If it passes, the run **fails** with
"Test passes now, remove it from …", so the list cannot silently go stale.
A test that is not listed must pass.

Categories:

| Category | Meaning |
|---|---|
| `JSON-LD 1.0` | Bug: the library implements JSON-LD 1.0, so these tests should pass |
| `JSON-LD 1.1` | Feature of JSON-LD 1.1, which is not implemented yet |
| `HTML` | Extracting JSON-LD from HTML is not implemented |
| `optional: …` | Optional feature (e.g. `I18nDatatype`, `CompoundLiteral`) |
| `non-normative` | Test of non-normative behaviour |
| `JSON-LD 1.1 (not marked as such)` | Set manually: the test is not marked as 1.1-only, but requires a 1.1 feature or 1.1 behaviour (e.g. relative `@vocab`, `@json`, `@prefix`, type-scoped contexts, `@version`, lists of lists, rejecting the empty term, `"1"`/`"0"` as native booleans, `omitGraph` by default) |
| `streaming only` | Set manually: requirement for streaming processors only (e.g. key order) |
| `framing: deliberate deviation (…)` | Set manually: this implementation deliberately differs (deep value matching, aggressive re-embedding; see ISSUE-110 and ISSUE-119 of the JSON-LD working group) |

The category is derived automatically from the test definition; a manually
changed category is kept when the list is regenerated.

### Regenerating the list

After fixing bugs, implementing features or updating a suite:

```sh
JSONLD_W3C_UPDATE_KNOWN_FAILURES=1 vendor/bin/phpunit --group w3c
git diff Test/Conformance/known-failures.json   # review the changes
```

In this mode no test fails; the list is rewritten with all failing tests.
