<?php

/*
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ML\JsonLD\Test\Conformance;

use ML\JsonLD\Exception\JsonLdException;
use ML\JsonLD\JsonLD;
use ML\JsonLD\NQuads;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs the official W3C JSON-LD test suites (json-ld-api, json-ld-framing,
 * json-ld-streaming) from Test/Fixtures/w3c/.
 *
 * Every test of every suite is run. Tests which are known to fail are listed
 * in known-failures.json together with a category (e.g. "JSON-LD 1.1"); they
 * are reported as incomplete. A listed test which passes makes the run fail,
 * so that the list is kept up to date.
 *
 * To regenerate known-failures.json, run:
 *
 *   JSONLD_W3C_UPDATE_KNOWN_FAILURES=1 vendor/bin/phpunit --group w3c
 *
 * The suites are served by PHP's built-in web server (see router.php) on the
 * port given in JSONLD_W3C_PORT (default 8091); no network access is needed.
 */
#[Group('w3c')]
class OfficialTestSuiteTest extends TestCase
{
    /** The test suites and their public base IRIs */
    const SUITES = array(
        'json-ld-api' => 'https://w3c.github.io/json-ld-api/tests/',
        'json-ld-framing' => 'https://w3c.github.io/json-ld-framing/tests/',
        'json-ld-streaming' => 'https://w3c.github.io/json-ld-streaming/tests/',
    );

    /** Test options which describe the test instead of configuring the processor */
    const META_OPTIONS = array(
        'specVersion', 'normative', 'processorFeature', 'useJCS',
        'httpStatus', 'redirectTo', 'httpLink', 'contentType',
    );

    /** @var Process The local web server */
    private static $server;

    /** @var DocumentLoader */
    private static $loader;

    /** @var array<string, string> Outcome of each test (test IRI => category) in update mode */
    private static $failures = array();

    public static function setUpBeforeClass(): void
    {
        $port = (int) (getenv('JSONLD_W3C_PORT') ?: 8091);

        self::$server = new Process(array(
            PHP_BINARY, '-S', 'localhost:' . $port, '-t', self::suitesDir(), __DIR__ . '/router.php'
        ));
        self::$server->setTimeout(null);
        // The server logs every request; its output must not be buffered, otherwise
        // the server blocks as soon as the pipe buffer is full
        self::$server->disableOutput();
        self::$server->start();

        $start = microtime(true);
        while (microtime(true) - $start < 5) {
            if ($fp = @fsockopen('localhost', $port)) {
                fclose($fp);
                self::$loader = new DocumentLoader('http://localhost:' . $port . '/');

                return;
            }
            usleep(50000);
        }

        throw new \RuntimeException('Could not start the PHP web server on port ' . $port . '.');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            self::$server->stop();
        }

        if (self::isUpdateMode()) {
            $existing = self::knownFailures();
            $result = array();
            foreach (self::$failures as $iri => $category) {
                // keep manually refined categories of tests which still fail
                $result[$iri] = isset($existing[$iri]) ? $existing[$iri] : $category;
            }
            ksort($result);

            file_put_contents(
                __DIR__ . '/known-failures.json',
                json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
            );
        }
    }

    /**
     * Provides all tests of all suites
     */
    public static function officialTests()
    {
        foreach (self::SUITES as $suite => $baseIri) {
            $dir = self::suitesDir() . '/' . $suite . '/tests/';
            $root = json_decode(file_get_contents($dir . 'manifest.jsonld'));

            foreach ($root->sequence as $manifestFile) {
                $manifest = json_decode(file_get_contents($dir . $manifestFile));
                $manifestIri = $baseIri . preg_replace('/\.jsonld$/', '', $manifestFile);

                foreach ($manifest->sequence as $test) {
                    yield $manifestIri . $test->{'@id'} => array($suite, $baseIri, $test);
                }
            }
        }
    }

    /**
     * Runs a single test and compares its outcome with known-failures.json
     */
    #[DataProvider('officialTests')]
    public function testOfficialSuite($suite, $baseIri, $test)
    {
        $iri = $this->dataName();
        $knownFailures = self::knownFailures();
        $failure = null;

        try {
            $this->runTest($suite, $baseIri, $test);
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            $failure = $e;
        } catch (\Throwable $e) {
            $failure = $e;
        }

        if (self::isUpdateMode()) {
            if (null !== $failure) {
                self::$failures[$iri] = self::categorize($test);
            }
            $this->addToAssertionCount(1);

            return;
        }

        if (isset($knownFailures[$iri])) {
            if (null === $failure) {
                $this->fail("Test passes now, remove it from Test/Conformance/known-failures.json: $iri");
            }

            $this->markTestIncomplete('Known failure (' . $knownFailures[$iri] . '): ' . $test->name);
        }

        if (null !== $failure) {
            throw $failure;
        }
    }

    /**
     * Executes a test according to its type
     */
    private function runTest($suite, $baseIri, $test)
    {
        $dir = self::suitesDir() . '/' . $suite . '/tests/';
        $types = (array) $test->{'@type'};
        $input = $baseIri . $test->input;
        $options = $this->buildOptions($baseIri, $test);

        if (in_array('jld:NegativeEvaluationTest', $types)) {
            try {
                $this->execute($types, $input, $dir, $baseIri, $test, $options);
            } catch (JsonLdException $e) {
                $this->assertSame($test->expectErrorCode, $e->getCode(), 'Unexpected error: ' . $e->getMessage());

                return;
            }

            $this->fail('Expected error "' . $test->expectErrorCode . '" was not raised');
        }

        $result = $this->execute($types, $input, $dir, $baseIri, $test, $options);

        if (in_array('jld:PositiveSyntaxTest', $types)) {
            $this->addToAssertionCount(1);

            return;
        }

        if (in_array('jld:ToRDFTest', $types)) {
            $expected = file_get_contents($dir . $test->expect);
            if (RdfDatasetComparator::isIsomorphic($expected, $result)) {
                $this->addToAssertionCount(1);

                return;
            }

            $this->assertSame(
                implode("\n", RdfDatasetComparator::normalize($expected)),
                implode("\n", RdfDatasetComparator::normalize($result)),
                'The datasets are not isomorphic'
            );

            return;
        }

        $expected = json_decode(file_get_contents($dir . $test->expect));
        $this->assertJsonLdEquals($expected, $result);

        // Compacted results are additionally compared after re-expansion (as the
        // order of arrays may be significant due to @container: @list)
        $hasContext = isset($test->context) || in_array('jld:CompactTest', $types);
        if ($hasContext && !in_array('jld:FrameTest', $types) && empty($test->option->ordered)) {
            // documents passed as objects have no URL, so the base has to be set explicitly
            $reexpandOptions = clone $options;
            if (false === isset($reexpandOptions->base)) {
                $reexpandOptions->base = $input;
            }

            $this->assertJsonLdEquals(
                JsonLD::expand($expected, $reexpandOptions),
                JsonLD::expand($result, $reexpandOptions),
                'Re-expanded result differs'
            );
        }
    }

    /**
     * Calls the API method corresponding to the test type
     *
     * @return mixed The result (a string in N-Quads format for ToRDF tests).
     */
    private function execute(array $types, $input, $dir, $baseIri, $test, $options)
    {
        $context = isset($test->context) ? $baseIri . $test->context : null;

        if (in_array('jld:ExpandTest', $types)) {
            return JsonLD::expand($input, $options);
        }

        if (in_array('jld:CompactTest', $types)) {
            return JsonLD::compact($input, $context, $options);
        }

        if (in_array('jld:FlattenTest', $types)) {
            return JsonLD::flatten($input, $context, $options);
        }

        if (in_array('jld:FrameTest', $types)) {
            return JsonLD::frame($input, $baseIri . $test->frame, $options);
        }

        if (in_array('jld:ToRDFTest', $types)) {
            $nquads = new NQuads();

            return $nquads->serialize(JsonLD::toRdf($input, $options));
        }

        if (in_array('jld:FromRDFTest', $types)) {
            $nquads = new NQuads();

            return JsonLD::fromRdf($nquads->parse(file_get_contents($dir . $test->input)), $options);
        }

        throw new \LogicException('Unsupported test type: ' . implode(', ', $types));
    }

    /**
     * Translates the test options into processor options
     */
    private function buildOptions($baseIri, $test)
    {
        $options = new \stdClass();

        if (isset($test->option)) {
            foreach (get_object_vars($test->option) as $key => $value) {
                if (false === in_array($key, self::META_OPTIONS)) {
                    $options->{$key} = $value;
                }
            }
        }

        // The base IRI defaults to the URL of the loaded document (which differs
        // from the input URL after a redirect), so it is only set if the test says so

        if (isset($options->expandContext)) {
            $options->expandContext = $baseIri . $options->expandContext;
        }

        // The test suites expect the defaults of the JSON-LD API; this
        // library keeps its former default for backward compatibility
        if (false === isset($options->compactToRelative)) {
            $options->compactToRelative = true;
        }

        $options->documentLoader = self::$loader;

        return $options;
    }

    /**
     * Asserts that two documents are equal according to the JSON-LD object comparison
     */
    private function assertJsonLdEquals($expected, $actual, $message = '')
    {
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

        $this->assertSame(
            json_encode(JsonLdComparator::canonicalize($expected), $flags),
            json_encode(JsonLdComparator::canonicalize($actual), $flags),
            $message
        );
    }

    /**
     * Derives the category of a failing test from its definition
     */
    private static function categorize($test)
    {
        $types = (array) $test->{'@type'};
        $option = isset($test->option) ? $test->option : new \stdClass();

        if (in_array('jld:HtmlTest', $types) || isset($option->processorFeature)) {
            return 'HTML';
        }

        if (isset($test->requires)) {
            return 'optional: ' . $test->requires;
        }

        if (isset($option->specVersion) && ('json-ld-1.1' === $option->specVersion)) {
            return 'JSON-LD 1.1';
        }

        if (isset($option->normative) && (false === $option->normative)) {
            return 'non-normative';
        }

        return 'JSON-LD 1.0';
    }

    /**
     * Returns the known failures (test IRI => category)
     */
    private static function knownFailures()
    {
        static $knownFailures = null;

        if (null === $knownFailures) {
            $file = __DIR__ . '/known-failures.json';
            $knownFailures = is_file($file) ? json_decode(file_get_contents($file), true) : array();
        }

        return $knownFailures;
    }

    private static function isUpdateMode()
    {
        return (bool) getenv('JSONLD_W3C_UPDATE_KNOWN_FAILURES');
    }

    private static function suitesDir()
    {
        return dirname(__DIR__) . '/Fixtures/w3c';
    }
}
