<?php

if ($_SERVER['REQUEST_URI'] === '/Test/Fixtures/json-ld-org/remote-doc-0005-in.jsonld') {
    header('Location: http://localhost:8080/Test/Fixtures/json-ld-org/remote-doc-0001-in.jsonld');
    http_response_code(301);
    return;
} elseif ($_SERVER['REQUEST_URI'] === '/Test/Fixtures/json-ld-org/remote-doc-0006-in.jsonld') {
    header('Location: http://localhost:8080/Test/Fixtures/json-ld-org/remote-doc-0001-in.jsonld');
    http_response_code(303);
    return;
} elseif ($_SERVER['REQUEST_URI'] === '/Test/Fixtures/json-ld-org/remote-doc-0007-in.jsonld') {
    header('Location: http://localhost:8080/Test/Fixtures/json-ld-org/remote-doc-0001-in.jsonld');
    http_response_code(307);
    return;
} elseif ($_SERVER['REQUEST_URI'] === '/Test/Fixtures/redirect/relative-location') {
    // relative redirect (absolute-path reference) to a document with a relative context Link header;
    // the Link header of this response must not be applied to the target
    header('Location: /Test/Fixtures/json-ld-org/remote-doc-0010-in.json');
    header('Link: <http://localhost:8080/Test/Fixtures/json-ld-org/remote-doc-0012-context1.jsonld>; rel="http://www.w3.org/ns/json-ld#context"');
    http_response_code(301);
    return;
}

// Alternate links (LoadDocumentCallback): followed only for documents that are not JSON
$alternateRoutes = array(
    // path => array(Content-Type, Link header or null)
    '/Test/Fixtures/alternate/json' => array('application/json', '<target>; rel="alternate"; type="application/ld+json"'),
    '/Test/Fixtures/alternate/suffix-json' => array('application/activity+json', '<target>; rel="alternate"; type="application/ld+json"'),
    '/Test/Fixtures/alternate/upper-case-json' => array('Application/JSON; charset=utf-8', null),
    '/Test/Fixtures/alternate/html' => array('text/html', '<target>; rel="Alternate meta"; type="Application/LD+JSON"'),
    '/Test/Fixtures/alternate/html-without-link' => array('text/html', null),
    '/Test/Fixtures/alternate/cycle-a' => array('text/html', '<cycle-b>; rel="alternate"; type="application/ld+json"'),
    '/Test/Fixtures/alternate/cycle-b' => array('text/html', '<cycle-a>; rel="alternate"; type="application/ld+json"'),
    '/Test/Fixtures/alternate/target' => array('application/ld+json', null),
);
if (isset($alternateRoutes[$_SERVER['REQUEST_URI']])) {
    list($contentType, $link) = $alternateRoutes[$_SERVER['REQUEST_URI']];
    header('Content-Type: ' . $contentType);
    if (null !== $link) {
        header('Link: ' . $link);
    }
    $name = basename($_SERVER['REQUEST_URI']);
    echo '{ "@id": "' . $name . '", "http://example.com/vocab#servedBy": "' . $name . '" }';
    return;
}

if ($_SERVER['REQUEST_URI'] === '/Test/Fixtures/json-ld-org/remote-doc-0009-in.jsonld') {
    header('Link: <remote-doc-0009-context.jsonld>; rel="http://www.w3.org/ns/json-ld#context"');
} elseif ($_SERVER['REQUEST_URI'] === '/Test/Fixtures/json-ld-org/remote-doc-0010-in.json') {
    header('Link: <remote-doc-0010-context.jsonld>; rel="http://www.w3.org/ns/json-ld#context"');
} elseif ($_SERVER['REQUEST_URI'] === '/Test/Fixtures/json-ld-org/remote-doc-0011-in.jldt') {
    header('Link: <remote-doc-0011-context.jsonld>; rel="http://www.w3.org/ns/json-ld#context"');
} elseif ($_SERVER['REQUEST_URI'] === '/Test/Fixtures/json-ld-org/remote-doc-0012-in.json') {
    header('Link: <remote-doc-0012-context1.jsonld>; rel="http://www.w3.org/ns/json-ld#context"');
    header('Link: <remote-doc-0012-context2.jsonld>; rel="http://www.w3.org/ns/json-ld#context"', false);
}

if (pathinfo($_SERVER['SCRIPT_FILENAME'])['extension'] === 'jsonld') {
    header('Content-Type: application/ld+json');
    readfile($_SERVER['SCRIPT_FILENAME']);
} elseif (pathinfo($_SERVER['SCRIPT_FILENAME'])['extension'] === 'json') {
    header('Content-Type: application/json');
    readfile($_SERVER['SCRIPT_FILENAME']);
} elseif (pathinfo($_SERVER['SCRIPT_FILENAME'])['extension'] === 'jldt') {
    header('Content-Type: application/jldTest+json');
    readfile($_SERVER['SCRIPT_FILENAME']);
} elseif (pathinfo($_SERVER['SCRIPT_FILENAME'])['extension'] === 'jldte') {
    header('Content-Type: application/jldTest');
    readfile($_SERVER['SCRIPT_FILENAME']);
} else {
    return false;
}
