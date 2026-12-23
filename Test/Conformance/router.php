<?php

/*
 * Router script for PHP's built-in web server which serves the W3C JSON-LD
 * test suites in Test/Fixtures/w3c/ under the same paths as
 * https://w3c.github.io/ (e.g. /json-ld-api/tests/expand/0001-in.jsonld).
 *
 * The HTTP behaviour some tests require (status code, redirects, Link
 * headers, and content type) is taken from the test options in the
 * manifests, as described in the README of the json-ld-api test suite.
 *
 * Start with: php -S localhost:<port> -t Test/Fixtures/w3c Test/Conformance/router.php
 */

$root = realpath(__DIR__ . '/../Fixtures/w3c');
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

// Only serve files below /<suite>/tests/
if (1 !== preg_match('#^/([a-z0-9-]+)/tests/(.+)$#', $path, $match)) {
    http_response_code(404);
    return true;
}

list(, $suite, $relativePath) = $match;
$suiteDir = $root . '/' . $suite . '/tests';
$file = realpath($suiteDir . '/' . $relativePath);

/**
 * Returns the HTTP options of all tests of a suite, indexed by input file
 *
 * The built-in web server runs this script for every request, so the index
 * is cached in the system's temp directory and rebuilt whenever a manifest
 * changes.
 */
function httpOptionsIndex($suiteDir)
{
    $manifestFiles = glob($suiteDir . '/*-manifest.jsonld');
    $newest = max(array_map('filemtime', $manifestFiles));
    $cacheFile = sys_get_temp_dir() . '/jsonld-w3c-router-' . md5($suiteDir) . '.json';

    if (is_file($cacheFile) && (filemtime($cacheFile) >= $newest)) {
        return json_decode(file_get_contents($cacheFile), true);
    }

    $index = array();
    foreach ($manifestFiles as $manifestFile) {
        $manifest = json_decode(file_get_contents($manifestFile));

        foreach ($manifest->sequence as $test) {
            if (isset($test->input) && isset($test->option)) {
                foreach (array('httpStatus', 'redirectTo', 'httpLink', 'contentType') as $option) {
                    if (isset($test->option->{$option})) {
                        $index[$test->input][$option] = $test->option->{$option};
                    }
                }
            }
        }
    }

    file_put_contents($cacheFile, json_encode($index), LOCK_EX);

    return $index;
}

$index = httpOptionsIndex($suiteDir);
$httpOptions = isset($index[$relativePath]) ? $index[$relativePath] : array();

if (isset($httpOptions['redirectTo'])) {
    http_response_code(isset($httpOptions['httpStatus']) ? (int) $httpOptions['httpStatus'] : 301);
    header('Location: /' . $suite . '/tests/' . $httpOptions['redirectTo']);
    return true;
}

if ((false === $file) || (0 !== strpos($file, $suiteDir . '/')) || (false === is_file($file))) {
    http_response_code(404);
    return true;
}

if (isset($httpOptions['httpStatus'])) {
    http_response_code((int) $httpOptions['httpStatus']);
}

if (isset($httpOptions['httpLink'])) {
    foreach ((array) $httpOptions['httpLink'] as $link) {
        header('Link: ' . $link, false);
    }
}

if (isset($httpOptions['contentType'])) {
    $contentType = $httpOptions['contentType'];
} else {
    $contentTypes = array(
        'jsonld' => 'application/ld+json',
        'json' => 'application/json',
        'html' => 'text/html',
        'nq' => 'application/n-quads',
    );
    $extension = pathinfo($file, PATHINFO_EXTENSION);
    $contentType = isset($contentTypes[$extension]) ? $contentTypes[$extension] : 'application/octet-stream';
}

header('Content-Type: ' . $contentType);
readfile($file);

return true;
