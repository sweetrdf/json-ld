<?php

/*
 * (c) Markus Lanthaler <mail@markus-lanthaler.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ML\JsonLD\Test;

use ML\JsonLD\Exception\JsonLdException;
use ML\JsonLD\JsonLD;
use ML\JsonLD\NQuads;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests JsonLD's API
 *
 * @author Markus Lanthaler <mail@markus-lanthaler.com>
 */
class JsonLDApiTest extends JsonTestCase
{
    /**
     * Tests the expansion API
     */
    #[Group('expansion')]
    public function testExpansion()
    {
        $path = dirname(__FILE__) . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR;
        $expected = json_decode(file_get_contents($path . 'sample-expanded.jsonld'));

        $input = $path . 'sample-in.jsonld';
        $this->assertJsonEquals($expected, JsonLD::expand($input), 'Passing the file path');

        $input = file_get_contents($input);
        $this->assertJsonEquals($expected, JsonLD::expand($input), 'Passing the raw input (string)');

        $input = json_decode($input);
        $this->assertJsonEquals($expected, JsonLD::expand($input), 'Passing the parsed object');
    }

    /**
     * Tests the compaction API
     */
    #[Group('compaction')]
    public function testCompaction()
    {
        $path = dirname(__FILE__) . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR;
        $expected = json_decode(file_get_contents($path . 'sample-compacted.jsonld'));

        $input   = $path . 'sample-in.jsonld';
        $context = $path . 'sample-context.jsonld';
        $this->assertJsonEquals($expected, JsonLD::compact($input, $context), 'Passing the file path');

        $input   = file_get_contents($input);
        $context = file_get_contents($context);
        $this->assertJsonEquals($expected, JsonLD::compact($input, $context), 'Passing the raw input (string)');

        $input   = json_decode($input);
        $context = json_decode($context);
        $this->assertJsonEquals($expected, JsonLD::compact($input, $context), 'Passing the parsed object');
    }

    /**
     * Tests that term-level language mappings are compared case-insensitively
     * during compaction (W3C json-ld-api test #tla01)
     *
     * @see https://github.com/lanthaler/JsonLD/issues/117
     */
    #[Group('compaction')]
    public function testCompactionWithMixedCaseLanguageMapping()
    {
        $path = dirname(__FILE__) . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR;
        $expected = json_decode(file_get_contents($path . 'language-case-out.jsonld'));

        $input   = $path . 'language-case-in.jsonld';
        $context = $path . 'language-case-context.jsonld';
        $this->assertJsonEquals($expected, JsonLD::compact($input, $context));
    }

    /**
     * Tests that language tags of values in the data are compared
     * case-insensitively when selecting a term for a list
     *
     * @see https://github.com/lanthaler/JsonLD/issues/117
     */
    #[Group('compaction')]
    public function testCompactionListWithMixedCaseLanguageInData()
    {
        $context = json_decode('{
            "@context": {
                "@language": "de",
                "termLL0": { "@id": "http://example.com/p", "@container": "@list" },
                "termLL1": { "@id": "http://example.com/p", "@container": "@list", "@language": "en" },
                "termLL2": { "@id": "http://example.com/p", "@container": "@list", "@language": null }
            }
        }');
        $input = json_decode('{
            "@id": "http://example.com/s",
            "http://example.com/p": [
                { "@list": [ { "@value": "a", "@language": "DE" } ] },
                { "@list": [ { "@value": "b", "@language": "EN" }, { "@value": "c", "@language": "en" } ] },
                { "@list": [ "d" ] }
            ]
        }');

        $compacted = JsonLD::compact($input, $context);

        $this->assertSame(array('a'), $compacted->termLL0);
        $this->assertSame(array('b', 'c'), $compacted->termLL1);
        $this->assertSame(array('d'), $compacted->termLL2);
    }

    /**
     * Tests that language tags of single values in the data are compared
     * case-insensitively with term-level and default language mappings
     */
    #[Group('compaction')]
    public function testCompactionValueWithMixedCaseLanguageInData()
    {
        $context = json_decode('{
            "@context": {
                "@language": "de",
                "de": "http://example.com/de",
                "en": { "@id": "http://example.com/en", "@language": "en" }
            }
        }');
        $input = json_decode('{
            "@id": "http://example.com/s",
            "http://example.com/de": { "@value": "Hallo", "@language": "DE" },
            "http://example.com/en": { "@value": "Hello", "@language": "EN" }
        }');

        $compacted = JsonLD::compact($input, $context);

        $this->assertSame('Hallo', $compacted->de);
        $this->assertSame('Hello', $compacted->en);
    }

    /**
     * Tests that default language, term-level language mappings, and
     * language tags of value objects are lowercased during expansion
     * (as required by JSON-LD 1.0)
     */
    #[Group('expansion')]
    public function testExpansionLowercasesLanguageMappings()
    {
        $input = json_decode('{
            "@context": {
                "@language": "DE",
                "en": { "@id": "http://example.com/en", "@language": "eN" }
            },
            "http://example.com/de": "Hallo",
            "en": "Hello",
            "http://example.com/us": { "@value": "Color", "@language": "EN-us" }
        }');
        $expected = json_decode('[{
            "http://example.com/de": [ { "@value": "Hallo", "@language": "de" } ],
            "http://example.com/en": [ { "@value": "Hello", "@language": "en" } ],
            "http://example.com/us": [ { "@value": "Color", "@language": "en-us" } ]
        }]');

        $this->assertJsonEquals($expected, JsonLD::expand($input));
    }

    /**
     * Tests that values which only differ in the case of their language tag
     * are treated as the same value by flatten, framing, and the document API
     */
    public function testValuesWithMixedCaseLanguageAreMerged()
    {
        $input = '{
            "@id": "http://example.com/s",
            "@type": "http://example.com/T",
            "http://example.com/p": [
                { "@value": "x", "@language": "EN" },
                { "@value": "x", "@language": "en" }
            ]
        }';
        $context = '{ "@context": { "@language": "en", "p": "http://example.com/p" } }';

        $flattened = JsonLD::flatten($input, $context);
        $this->assertSame('x', $flattened->{'@graph'}[0]->p, 'flatten');

        $frame = '{
            "@context": { "@language": "en", "p": "http://example.com/p" },
            "@type": "http://example.com/T",
            "p": "x"
        }';
        $framed = JsonLD::frame($input, $frame);
        $this->assertSame('x', $framed->{'@graph'}[0]->p, 'frame');

        $value = JsonLD::getDocument($input)->getGraph()->getNode('http://example.com/s')
            ->getProperty('http://example.com/p');
        $this->assertInstanceOf('ML\JsonLD\LanguageTaggedString', $value, 'document API');
        $this->assertSame('en', $value->getLanguage(), 'document API');
    }

    /**
     * Tests that indexed values with mixed-case language tags are compacted
     * against an index container with a language mapping
     */
    #[Group('compaction')]
    public function testCompactionIndexContainerWithMixedCaseLanguage()
    {
        $context = '{
            "@context": {
                "p": { "@id": "http://example.com/p", "@container": "@index", "@language": "en" }
            }
        }';
        $input = '{
            "@id": "http://example.com/s",
            "http://example.com/p": { "@value": "x", "@language": "EN", "@index": "a" }
        }';

        $compacted = JsonLD::compact($input, $context);

        $this->assertSame('x', $compacted->p->a);
    }

    /**
     * Tests that a container mapping which is not a string (as allowed by
     * JSON-LD 1.1) is rejected with a proper error message
     */
    public function testArrayContainerMappingIsRejected()
    {
        $input = '{
            "@context": { "p": { "@id": "http://example.com/p", "@container": [ "@graph", "@index" ] } },
            "p": {}
        }';

        try {
            JsonLD::expand($input);
            $this->fail('Expected an invalid container mapping error');
        } catch (JsonLdException $e) {
            $this->assertSame(JsonLdException::INVALID_CONTAINER_MAPPING, $e->getCode());
            $this->assertStringContainsString('["@graph","@index"]', $e->getMessage());
        }
    }

    /**
     * Tests that rdf:nil used only as subject (not terminating a list) is
     * converted without errors (W3C fromRdf test #t0023)
     */
    public function testFromRdfWithNilAsSubject()
    {
        $nquads = new NQuads();
        $quads = $nquads->parse(
            '<http://www.w3.org/1999/02/22-rdf-syntax-ns#nil> <http://example.com/foo> <http://example.com/bar> .'
        );

        set_error_handler(function ($severity, $message) {
            throw new \ErrorException($message, 0, $severity);
        });

        try {
            $result = JsonLD::fromRdf($quads);
        } finally {
            restore_error_handler();
        }

        $expected = json_decode('[{
            "@id": "http://www.w3.org/1999/02/22-rdf-syntax-ns#nil",
            "http://example.com/foo": [ { "@id": "http://example.com/bar" } ]
        }]');
        $this->assertJsonEquals($expected, $result);
    }

    /**
     * Tests the flattening API
     */
    #[Group('flattening')]
    public function testFlatten()
    {
        $path = dirname(__FILE__) . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR;
        $expected = json_decode(file_get_contents($path . 'sample-flattened.jsonld'));

        $input   = $path . 'sample-in.jsonld';
        $context = $path . 'sample-context.jsonld';
        $this->assertJsonEquals($expected, JsonLD::flatten($input, $context), 'Passing the file path');

        $input   = file_get_contents($input);
        $context = file_get_contents($context);
        $this->assertJsonEquals($expected, JsonLD::flatten($input, $context), 'Passing the raw input (string)');

        $input   = json_decode($input);
        $context = json_decode($context);
        $this->assertJsonEquals($expected, JsonLD::flatten($input, $context), 'Passing the parsed object');
    }

    /**
     * Tests the framing API
     *
     * This test intentionally uses the same fixtures as the flattening tests.
     */
    #[Group('framing')]
    public function testFrame()
    {
        $path = dirname(__FILE__) . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR;
        $expected = json_decode(file_get_contents($path . 'sample-flattened.jsonld'));

        $input   = $path . 'sample-in.jsonld';
        $context = $path . 'sample-context.jsonld';
        $this->assertJsonEquals($expected, JsonLD::frame($input, $context), 'Passing the file path');

        $input   = file_get_contents($input);
        $context = file_get_contents($context);
        $this->assertJsonEquals($expected, JsonLD::frame($input, $context), 'Passing the raw input (string)');

        $input   = json_decode($input);
        $context = json_decode($context);
        $this->assertJsonEquals($expected, JsonLD::frame($input, $context), 'Passing the parsed object');
    }

    /**
     * Expanding (and thus every operation) modifies a document passed as
     * object: e.g. its @context is removed, while the compact keys stay
     *
     * Legacy behaviour (group "legacy"): a known defect, kept for backward
     * compatibility in 1.x. Reconsider for the next major version.
     */
    #[Group('legacy')]
    public function testExpansionModifiesPassedDocument(): void
    {
        $document = json_decode('{ "@context": { "p": "http://example.com/p" }, "@id": "http://example.com/a", "p": "v" }');

        JsonLD::expand($document);

        $this->assertFalse(property_exists($document, '@context'));
        $this->assertTrue(property_exists($document, 'p'));
    }

    /**
     * Framing modifies a frame passed as object: its @context is removed
     *
     * Legacy behaviour (group "legacy"): a known defect, kept for backward
     * compatibility in 1.x. Reconsider for the next major version.
     */
    #[Group('legacy')]
    public function testFramingModifiesPassedFrame(): void
    {
        $frame = json_decode('{ "@context": { "p": "http://example.com/p" }, "p": {} }');

        JsonLD::frame(json_decode('{ "@id": "http://example.com/a", "http://example.com/p": "v" }'), $frame);

        $this->assertEquals(json_decode('{ "p": {} }'), $frame);
    }

    /**
     * Tests the document API
     *
     * This test intentionally uses the same fixtures as the flattening tests.
     */
    public function testGetDocument()
    {

        $path = dirname(__FILE__) . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR;
        $expected = json_decode(file_get_contents($path . 'sample-serialized-document.jsonld'));

        $input   = $path . 'sample-in.jsonld';
        $this->assertJsonEquals($expected, JsonLD::getDocument($input)->toJsonLd(), 'Passing the file path');

        $input   = file_get_contents($input);
        $this->assertJsonEquals($expected, JsonLD::getDocument($input)->toJsonLd(), 'Passing the raw input (string)');

        $input   = json_decode($input);
        $this->assertJsonEquals($expected, JsonLD::getDocument($input)->toJsonLd(), 'Passing the parsed object');
    }

    /**
     * Only strings are expanded to IRIs for a term with "@type": "@id" or
     * "@vocab", native values stay values without type (Value Expansion
     * algorithm; W3C test expand #t0088)
     */
    public function testNativeValuesAreNotExpandedToIris(): void
    {
        $input = '{
            "@context": {
                "@vocab": "http://example.org/",
                "@base": "http://example.com/",
                "coerceId": { "@type": "@id" },
                "coerceVocab": { "@type": "@vocab" }
            },
            "coerceId": [ "string", true, 0, 1.5 ],
            "coerceVocab": [ "string", false, 2 ]
        }';

        $expected = '[ {
            "http://example.org/coerceId": [
                { "@id": "http://example.com/string" },
                { "@value": true }, { "@value": 0 }, { "@value": 1.5 }
            ],
            "http://example.org/coerceVocab": [
                { "@id": "http://example.org/string" },
                { "@value": false }, { "@value": 2 }
            ]
        } ]';

        $this->assertJsonEquals(json_decode($expected), JsonLD::expand($input));

        $quads = (new NQuads())->serialize(JsonLD::toRdf($input));
        $this->assertStringContainsString('"true"^^<http://www.w3.org/2001/XMLSchema#boolean>', $quads);
        $this->assertStringContainsString('"2"^^<http://www.w3.org/2001/XMLSchema#integer>', $quads);
        $this->assertStringNotContainsString('<http://example.com/0>', $quads);
    }

    /**
     * An absolute IRI in a term definition is used as is, also if the
     * context has a vocabulary mapping (before, "urn:isbn:1" became
     * "http://example.org/urnisbn:1"); only terms are prefixes of compact
     * IRIs (IRI Expansion algorithm)
     */
    public function testAbsoluteIriInTermDefinitionIsNotChangedByVocab(): void
    {
        $input = '{
            "@context": {
                "@vocab": "http://example.org/",
                "isbn": "urn:isbn:1",
                "mail": { "@id": "mailto:info@example.com" },
                "ex": "http://example.com/ns#",
                "compact": "ex:term"
            },
            "isbn": "a", "mail": "b", "compact": "c"
        }';

        $expanded = JsonLD::expand($input)[0];

        $this->assertSame('a', $expanded->{'urn:isbn:1'}[0]->{'@value'});
        $this->assertSame('b', $expanded->{'mailto:info@example.com'}[0]->{'@value'});
        $this->assertSame('c', $expanded->{'http://example.com/ns#term'}[0]->{'@value'});
    }

    /**
     * A value containing a colon is a compact IRI only if its prefix is a
     * term, an absolute IRI only if it starts with a scheme; otherwise it is
     * a relative IRI reference, e.g. "#a:b" (W3C tests expand #t0109,
     * #t0117, #t0118)
     */
    public function testRelativeIriReferenceWithColonIsResolved(): void
    {
        $input = '{
            "@context": {
                "@base": "https://example.org/dir/",
                "@vocab": "http://example.org/vocab/",
                "ref": { "@id": "http://example.org/ref", "@type": "@id" }
            },
            "@id": "#a:b",
            "ref": [ "#c:d", "./e:f", "urn:x:y", "_:b0" ],
            ":key": "value"
        }';

        $expanded = JsonLD::expand($input)[0];

        $this->assertSame('https://example.org/dir/#a:b', $expanded->{'@id'});
        $this->assertSame(
            array('https://example.org/dir/#c:d', 'https://example.org/dir/e:f', 'urn:x:y', '_:b0'),
            array_map(function ($node) {
                return $node->{'@id'};
            }, $expanded->{'http://example.org/ref'})
        );
        $this->assertSame('value', $expanded->{'http://example.org/vocab/:key'}[0]->{'@value'});
    }

    /**
     * A compact IRI whose prefix is the term being defined is a cyclic IRI
     * mapping (W3C test expand #ter10)
     */
    public function testPrefixReferringToTheTermBeingDefinedIsACycle(): void
    {
        $this->expectException(JsonLdException::class);
        $this->expectExceptionMessage('Cycle in context definition detected');

        JsonLD::expand('{ "@context": { "term": { "@id": "term:term" } }, "term": "x" }');
    }

    /**
     * A context may be an object of any class, not only stdClass; context
     * processing unsets the processed entries, which a declared property
     * survives for property_exists()
     */
    public function testContextObjectOfAnyClassIsProcessed(): void
    {
        $context = new class () {
            public $ex = 'http://example.com/ns#';
            public $name = 'ex:name';
        };

        $expanded = JsonLD::expand((object) array('@context' => $context, 'name' => 'v'))[0];

        $this->assertSame('v', $expanded->{'http://example.com/ns#name'}[0]->{'@value'});
    }
}
