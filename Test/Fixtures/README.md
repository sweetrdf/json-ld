# Test fixtures

| Path | Content | Used by |
|---|---|---|
| `*.jsonld` (this folder) | Small documents for the library's own unit tests | `Test/*Test.php` |
| `w3c/` | Official W3C JSON-LD test suites (current) | `Test/Conformance/` |
| `json-ld-org/` | Old JSON-LD 1.0 test suite from json-ld.org | `Test/W3CTestSuiteTest.php` |

## `w3c/`: official W3C test suites

Each folder mirrors the `tests/` folder of a W3C repository, so that the path
below `w3c/` matches the public URL (`https://w3c.github.io/<repository>/tests/…`).

| Folder | Source | Commit | Date |
|---|---|---|---|
| `w3c/json-ld-api/` | https://github.com/w3c/json-ld-api (`tests/`) | `fd4f7eb41f679fb73a54923143c473c3a1d06093` | 2026-11-18 |
| `w3c/json-ld-framing/` | https://github.com/w3c/json-ld-framing (`tests/`) | `3bf782ba9a40dd1b143435abe386d38df64f2b47` | 2026-06-09 |
| `w3c/json-ld-streaming/` | https://github.com/w3c/json-ld-streaming (`tests/`) | `ce9bd3912b555d8d75fb0ed0190eaa44d0d13fd5` | 2026-12-04 |

The files are covered by the dual-licensing approach described in
[Licenses for W3C Test Suites](https://www.w3.org/Consortium/Legal/2008/04-testsuite-copyright.html),
see the `LICENSE.md` file in each folder. They are not part of the
Composer package (`Test export-ignore` in `.gitattributes`) and are stored
byte-identical (`-text` in `.gitattributes`, some tests contain CR characters).

Not copied: build tools (`Rakefile`, `*.haml`, `*.rb`) and HTML renderings of the
manifests (`index.html`, `*manifest.html`, `vocab.html`).

### Local modifications

Keep this list up to date; re-apply the changes after updating a suite.

| File | Change | Reason |
|---|---|---|
| `w3c/json-ld-api/tests/expand-manifest.jsonld` | Removed the second, identical entry of `#t0133` | Duplicate test ID (PHPUnit requires unique test names) |

### Updating a suite

```sh
# 1. Fetch only the tests folder (example: json-ld-api)
git clone --depth 1 --filter=blob:none --sparse https://github.com/w3c/json-ld-api.git /tmp/json-ld-api
git -C /tmp/json-ld-api sparse-checkout set tests
git -C /tmp/json-ld-api log -1 --format='%H %cs'   # note commit and date in the table above

# 2. Replace the local copy
rsync -a --delete \
  --exclude='/Rakefile' --exclude='/*.haml' --exclude='/*.rb' \
  --exclude='/index.html' --exclude='/manifest.html' --exclude='/*-manifest.html' --exclude='/vocab.html' \
  /tmp/json-ld-api/tests/ Test/Fixtures/w3c/json-ld-api/tests/

# 3. Re-apply the local modifications listed above, then regenerate the
#    list of known failures (see Test/Conformance/README.md)
```

## `json-ld-org/`: old JSON-LD 1.0 test suite

The test suite formerly published at http://json-ld.org/test-suite/ (JSON-LD 1.0,
including the 1.0 framing draft). It is no longer maintained upstream; the
current tests are in `w3c/`. It is kept because it contains tests (e.g. for the
1.0 framing algorithm and error handling) which this library implements.

### Local modifications

The files were adapted before they were added to this repository, e.g. URLs
point to the local web server (`http://localhost:8080/Test/Fixtures/json-ld-org/`)
started by `Test/W3CTestSuiteTest.php`, and some HTTP behaviour is emulated in
`Test/router.php`.
