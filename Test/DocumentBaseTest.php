<?php

declare(strict_types=1);

/*
 * (c) Markus Lanthaler <mail@markus-lanthaler.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ML\JsonLD\Test;

use ML\IRI\IRI;
use ML\JsonLD\DocumentLoaderInterface;
use ML\JsonLD\JsonLD;
use ML\JsonLD\RemoteDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which base IRI is used: the URL of a loaded document, the base
 * option, or none
 *
 * See the expand() and compact() methods and the Context Processing
 * algorithm ("@context": null resets to the original base URL) of the
 * JSON-LD 1.1 Processing Algorithms and API.
 */
class DocumentBaseTest extends JsonTestCase
{
    private const DOCUMENT_URL = 'http://example.com/dir/doc.jsonld';

    private const CONTEXT = '{ "p": { "@id": "http://example.com/vocab#p", "@type": "@id" } }';

    private const DOCUMENT = '{
        "@context": { "p": { "@id": "http://example.com/vocab#p", "@type": "@id" } },
        "@id": "http://example.com/dir/node",
        "@type": "http://example.com/types/T",
        "p": [
            "http://example.com/parent",
            "http://example.com/dir/doc.jsonld#fragment",
            "http://other.example.org/x"
        ]
    }';

    /**
     * With compactToRelative (JSON-LD API default), IRIs are compacted
     * relative to the document URL (W3C json-ld-api compact tests #t0045,
     * #t0066)
     */
    public function testCompactionUsesDocumentUrlAsBase(): void
    {
        $options = $this->options(array(), array('compactToRelative' => true));
        $compacted = JsonLD::compact(self::DOCUMENT_URL, $this->context(), $options);

        $this->assertSame('node', $compacted->{'@id'});
        $this->assertSame(array('../parent', '#fragment', 'http://other.example.org/x'), $compacted->p);
    }

    /**
     * By default, IRIs are not compacted relative to the document URL, only
     * relative to the base option (set compactToRelative to true for the
     * JSON-LD behaviour)
     *
     * Legacy behaviour (group "legacy"): deviates from the JSON-LD
     * specification, kept for backward compatibility in 1.x. Reconsider
     * for the next major version.
     */
    #[Group('legacy')]
    public function testCompactionIgnoresDocumentUrlByDefault(): void
    {
        $compacted = JsonLD::compact(self::DOCUMENT_URL, $this->context(), $this->options());
        $this->assertSame('http://example.com/dir/node', $compacted->{'@id'});

        $flattened = JsonLD::flatten(self::DOCUMENT_URL, $this->context(), $this->options());
        $this->assertSame('http://example.com/dir/node', $this->nodeWithPropertyP($flattened)->{'@id'});

        $frame = json_decode('{ "@context": ' . self::CONTEXT . ', "p": {} }');
        $framed = JsonLD::frame(self::DOCUMENT_URL, $frame, $this->options());
        $this->assertSame('http://example.com/dir/node', $this->nodeWithPropertyP($framed)->{'@id'});
    }

    /**
     * With compactToRelative set to false, IRIs are never compacted to
     * relative IRIs, not even against the base option or a @base in the
     * context (W3C json-ld-api compact test #tr002)
     */
    public function testCompactToRelativeFalse(): void
    {
        $options = $this->options(array(), array('compactToRelative' => false, 'base' => 'http://example.com/dir/'));

        $compacted = JsonLD::compact(self::DOCUMENT_URL, $this->context(), $options);
        $this->assertSame('http://example.com/dir/node', $compacted->{'@id'});

        $context = json_decode('{ "@context": { "@base": "http://example.com/dir/" } }');
        $compacted = JsonLD::compact(self::DOCUMENT_URL, $context, $options);
        $this->assertSame('http://example.com/dir/node', $compacted->{'@id'});

        $compacted = JsonLD::compact(self::DOCUMENT_URL, $context, $this->options());
        $this->assertSame('node', $compacted->{'@id'}, 'A @base in the context is used by default');
    }

    public function testCompactionBaseOptionOverridesDocumentUrl(): void
    {
        $options = $this->options(array(), array('base' => 'http://example.com/'));
        $compacted = JsonLD::compact(self::DOCUMENT_URL, $this->context(), $options);

        $this->assertSame('dir/node', $compacted->{'@id'});
        $this->assertSame(array('parent', 'dir/doc.jsonld#fragment', 'http://other.example.org/x'), $compacted->p);
    }

    public function testCompactionOfParsedInputWithoutBaseKeepsAbsoluteIris(): void
    {
        $expanded = JsonLD::expand(self::DOCUMENT_URL, $this->options());
        $compacted = JsonLD::compact($expanded, $this->context());

        $this->assertSame('http://example.com/dir/node', $compacted->{'@id'});
    }

    /**
     * flatten() and frame() compact their result like compact() does
     */
    public function testFlatteningAndFramingUseDocumentUrlAsBase(): void
    {
        $options = $this->options(array(), array('compactToRelative' => true));

        $flattened = JsonLD::flatten(self::DOCUMENT_URL, $this->context(), $options);
        $this->assertSame('node', $this->nodeWithPropertyP($flattened)->{'@id'});

        $frame = json_decode('{ "@context": ' . self::CONTEXT . ', "p": {} }');
        $framed = JsonLD::frame(self::DOCUMENT_URL, $frame, $options);
        $this->assertSame('node', $this->nodeWithPropertyP($framed)->{'@id'});
    }

    /**
     * The frame is a document of its own: relative IRIs in it are resolved
     * against its URL, while the result is compacted relative to the input
     */
    public function testRelativeIrisInFrameAreResolvedAgainstFrameUrl(): void
    {
        $frameUrl = 'http://example.com/types/frame.jsonld';
        $options = $this->options(array(
            $frameUrl => '{ "@context": ' . self::CONTEXT . ', "@type": "T" }',
        ));

        $framed = JsonLD::frame(self::DOCUMENT_URL, $frameUrl, $options);

        $this->assertSame('http://example.com/dir/node', $this->nodeWithPropertyP($framed)->{'@id'});
    }

    public function testRelativeIrisInFrameObjectAreResolvedAgainstBaseOption(): void
    {
        $frame = '{ "@context": ' . self::CONTEXT . ', "@type": "T" }';
        $options = array('base' => 'http://example.com/types/');

        $framed = JsonLD::frame(json_decode(self::DOCUMENT), json_decode($frame), $options);

        // the result is compacted relative to the base option as well
        $this->assertSame('../dir/node', $this->nodeWithPropertyP($framed)->{'@id'});
    }

    /**
     * Without any base, a relative IRI in the frame stays relative (and
     * matches nothing); this used to raise "Undefined array key" warnings
     */
    public function testRelativeIrisInFrameObjectWithoutBase(): void
    {
        $frame = '{ "@context": ' . self::CONTEXT . ', "@type": "T" }';

        $framed = JsonLD::frame(json_decode(self::DOCUMENT), json_decode($frame));

        $this->assertSame(array(), $framed->{'@graph'});
    }

    /**
     * W3C json-ld-api expand test #t0060
     */
    public function testNullContextRestoresDocumentUrlAsBase(): void
    {
        $options = $this->options(array(self::DOCUMENT_URL => $this->nullContextDocument()));
        $expanded = JsonLD::expand(self::DOCUMENT_URL, $options);

        $this->assertSame('http://example.com/c', $this->idAfterNullContext($expanded));
    }

    public function testNullContextRestoresBaseOption(): void
    {
        $options = array('base' => 'http://base.example.org/x/y');
        $expanded = JsonLD::expand(json_decode($this->nullContextDocument()), $options);

        $this->assertSame('http://base.example.org/c', $this->idAfterNullContext($expanded));
    }

    /**
     * Without a base IRI, relative IRIs stay relative; they must not be
     * resolved against an empty IRI (which turned "../c" into "/c")
     */
    public function testNullContextWithoutBaseKeepsRelativeIris(): void
    {
        $document = $this->nullContextDocument();

        $this->assertSame('../c', $this->idAfterNullContext(JsonLD::expand(json_decode($document))));
        $this->assertSame('../c', $this->idAfterNullContext(JsonLD::expand($document)), 'Passing the raw input (string)');
    }

    /**
     * A JSON-LD document passed as string has no URL; the document text
     * itself was used as base IRI before
     */
    public function testJsonTextInputHasNoBase(): void
    {
        $expanded = JsonLD::expand('{ "@id": "../x", "http://example.com/vocab#p": "v" }');

        $this->assertSame('../x', $expanded[0]->{'@id'});
    }

    /**
     * The node-centric API resolves relative node and graph names against
     * the document's IRI, which is the base option only, not the document URL
     *
     * Legacy behaviour (group "legacy"): deviates from the JSON-LD
     * specification, kept for backward compatibility in 1.x. Reconsider
     * for the next major version.
     */
    #[Group('legacy')]
    public function testGetDocumentIriIsBaseOption(): void
    {
        $this->assertSame('', JsonLD::getDocument(self::DOCUMENT_URL, $this->options())->getIri());

        $options = $this->options(array(), array('base' => 'http://example.com/base/'));
        $this->assertSame('http://example.com/base/', JsonLD::getDocument(self::DOCUMENT_URL, $options)->getIri());
    }

    /**
     * A relative document URL (e.g. a file path) is used to expand the
     * document, although a base IRI must be absolute; IRIs are not
     * compacted against it
     *
     * Legacy behaviour (group "legacy"): deviates from the JSON-LD
     * specification, kept for backward compatibility in 1.x. Reconsider
     * for the next major version.
     */
    #[Group('legacy')]
    public function testRelativeDocumentUrlIsOnlyUsedForExpansion(): void
    {
        $loader = $this->loader(array(
            'doc' => new RemoteDocument('dir/doc.jsonld', json_decode('{ "@id": "x", "http://example.com/vocab#p": "v" }')),
        ));
        $options = array('documentLoader' => $loader);

        $this->assertSame('dir/x', JsonLD::expand('doc', $options)[0]->{'@id'});
        $this->assertSame('dir/x', JsonLD::compact('doc', $this->context(), $options)->{'@id'});
    }

    /**
     * RemoteDocument::$document may be the raw payload
     */
    public function testRawPayloadOfDocumentLoaderIsParsed(): void
    {
        $loader = $this->loader(array(
            self::DOCUMENT_URL => new RemoteDocument(self::DOCUMENT_URL, self::DOCUMENT),
        ));

        $compacted = JsonLD::compact(self::DOCUMENT_URL, $this->context(), array('documentLoader' => $loader));

        $this->assertSame('http://example.com/dir/node', $compacted->{'@id'});
    }

    /**
     * A relative base option passed as string is accepted and used to
     * expand the document, although a base IRI must be absolute (a relative
     * IRI object is rejected)
     *
     * compact(), flatten(), frame() and toRdf() accept it like expand()
     * (up to 1.4.3 they threw an InvalidArgumentException, as the options
     * were merged twice); they never compact against a relative base, and
     * toRdf() drops relative IRIs.
     *
     * Legacy behaviour (group "legacy"): deviates from the JSON-LD
     * specification, kept for backward compatibility in 1.x. Reconsider
     * for the next major version.
     */
    #[Group('legacy')]
    public function testRelativeBaseOptionStringIsAccepted(): void
    {
        $document = '{ "@id": "x", "http://example.com/vocab#p": "v" }';
        $context = '{ "@context": { "p": "http://example.com/vocab#p" } }';

        foreach (array('dir/doc.jsonld' => 'dir/x', '' => 'x') as $base => $id) {
            $options = array('base' => $base);
            $this->assertSame($id, JsonLD::expand($document, $options)[0]->{'@id'}, "base '$base'");
            $this->assertSame($id, JsonLD::compact($document, $context, $options)->{'@id'}, "base '$base'");
            $this->assertSame($id, JsonLD::flatten($document, $context, $options)->{'@graph'}[0]->{'@id'}, "base '$base'");
            $this->assertSame($id, JsonLD::frame($document, $context, $options)->{'@graph'}[0]->{'@id'}, "base '$base'");
            $this->assertSame(array(), JsonLD::toRdf($document, $options), "base '$base'");
        }
    }

    public static function nonAbsoluteBaseOptions(): array
    {
        return array(
            'relative path' => array('dir/doc.jsonld'),
            'empty' => array(''),
            'absolute path' => array('/dir/doc.jsonld'),
        );
    }

    /**
     * getDocument() rejects a base option that is not an absolute IRI, as
     * in 1.4.3: node IRIs, already resolved during expansion, would be
     * resolved against the document IRI again ("x" against "dir/doc.jsonld"
     * would become "dir/dir/x")
     *
     * Legacy behaviour (group "legacy"): unlike the other operations, kept
     * for backward compatibility in 1.x. Reconsider for the next major
     * version (e.g. use no document IRI for a relative base).
     */
    #[Group('legacy')]
    #[DataProvider('nonAbsoluteBaseOptions')]
    public function testGetDocumentRejectsNonAbsoluteBase(string $base): void
    {
        $this->expectException(\InvalidArgumentException::class);

        JsonLD::getDocument('{ "@id": "x", "http://example.com/vocab#p": "v" }', array('base' => $base));
    }

    /**
     * Resolving against a relative base IRI turns ".." segments into an
     * absolute path ("../c" against "doc.jsonld" or "dir/doc.jsonld" becomes
     * "/c" instead of "../c" or "c"); caused by ML\IRI\IRI::resolve(), which
     * expects an absolute base
     *
     * Legacy behaviour (group "legacy"): a known defect, kept for backward
     * compatibility in 1.x. Reconsider for the next major version.
     */
    #[Group('legacy')]
    public function testRelativeBaseLosesParentSegments(): void
    {
        $document = json_decode('{ "@id": "../c", "http://example.com/vocab#p": "v" }');

        $this->assertSame('/c', JsonLD::expand($document, array('base' => 'doc.jsonld'))[0]->{'@id'});
        $this->assertSame('/c', JsonLD::expand($document, array('base' => 'dir/doc.jsonld'))[0]->{'@id'});
    }

    public static function invalidBaseOptions(): array
    {
        return array(
            'relative IRI object' => array(new IRI('../x')),
            'neither string nor IRI' => array(42),
        );
    }

    /**
     * Unchanged: these were rejected before as well
     */
    #[DataProvider('invalidBaseOptions')]
    public function testInvalidBaseOptionIsRejected(mixed $base): void
    {
        $this->expectException(\InvalidArgumentException::class);

        JsonLD::expand(json_decode(self::DOCUMENT), array('base' => $base));
    }

    /**
     * The context of a context Link header is applied after the
     * expandContext option (JSON-LD 1.1 API, expand() method)
     */
    public function testContextLinkHeaderIsAppliedAfterExpandContext(): void
    {
        $contextUrl = 'http://example.com/context.jsonld';
        $loader = $this->loader(array(
            self::DOCUMENT_URL => new RemoteDocument(
                self::DOCUMENT_URL,
                json_decode('{ "@id": "node", "term": "v" }'),
                'application/json',
                $contextUrl
            ),
            $contextUrl => new RemoteDocument($contextUrl, json_decode('{ "@context": { "term": "http://example.com/link#term" } }')),
        ));
        $options = array(
            'documentLoader' => $loader,
            'expandContext' => json_decode('{ "term": "http://example.com/expandContext#term" }'),
        );

        $expanded = JsonLD::expand(self::DOCUMENT_URL, $options);

        $this->assertTrue(property_exists($expanded[0], 'http://example.com/link#term'));
        $this->assertSame('http://example.com/dir/node', $expanded[0]->{'@id'});
    }

    /**
     * The default document loader is used for calls without options as
     * well (it was ignored unless options were passed)
     */
    public function testDefaultDocumentLoaderIsUsedWithoutOptions(): void
    {
        $default = new \ReflectionProperty(JsonLD::class, 'documentLoader');
        $previous = $default->getValue();

        try {
            JsonLD::setDefaultDocumentLoader($this->options()['documentLoader']);

            $this->assertSame('http://example.com/dir/node', JsonLD::expand(self::DOCUMENT_URL)[0]->{'@id'});
        } finally {
            $default->setValue(null, $previous);
        }
    }

    private function context(): object
    {
        return json_decode('{ "@context": ' . self::CONTEXT . ' }');
    }

    /**
     * Options with a document loader serving DOCUMENT and the passed documents
     *
     * @param array $documents JSON texts by URL.
     * @param array $options   Further options.
     */
    private function options(array $documents = array(), array $options = array()): array
    {
        $documents += array(self::DOCUMENT_URL => self::DOCUMENT);

        foreach ($documents as $url => $document) {
            $documents[$url] = new RemoteDocument($url, json_decode($document), 'application/ld+json');
        }

        $options['documentLoader'] = $this->loader($documents);

        return $options;
    }

    /**
     * A document loader serving the passed documents, without network access
     *
     * @param RemoteDocument[] $documents The documents by requested URL.
     */
    private function loader(array $documents): DocumentLoaderInterface
    {
        return new class ($documents) implements DocumentLoaderInterface {
            private array $documents;

            public function __construct(array $documents)
            {
                $this->documents = $documents;
            }

            public function loadDocument($url): RemoteDocument
            {
                if (false === isset($this->documents[$url])) {
                    throw new \LogicException("Unexpected request for $url");
                }

                // a fresh copy, like a real loader (the library modifies loaded documents)
                $document = clone $this->documents[$url];
                $document->document = unserialize(serialize($document->document));

                return $document;
            }
        };
    }

    private function nodeWithPropertyP(object $document): object
    {
        foreach ($document->{'@graph'} as $node) {
            if (property_exists($node, 'p')) {
                return $node;
            }
        }

        $this->fail('No node with property p in ' . JsonLD::toString($document));
    }

    private function nullContextDocument(): string
    {
        return '{
            "@context": { "@base": "http://other.example.org/base/" },
            "@id": "a",
            "http://example.com/vocab#p": { "@context": null, "@id": "../c" }
        }';
    }

    private function idAfterNullContext(array $expanded): string
    {
        return $expanded[0]->{'http://example.com/vocab#p'}[0]->{'@id'};
    }
}
