<?php

/*
 * (c) Markus Lanthaler <mail@markus-lanthaler.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ML\JsonLD\Test;

use ML\IRI\IRI;
use ML\JsonLD\Exception\JsonLdException;
use ML\JsonLD\FileGetContentsLoader;
use ML\JsonLD\JsonLD;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Test the parsing of a JSON-LD document into a Document.
 */
class FileGetContentsLoaderTest extends TestCase
{

    protected $iri;

    protected $loader;

    /** Temporary directory with local test documents */
    private ?string $tempDir = null;

    /** Working directory to restore after a test */
    private ?string $previousCwd = null;

    public function setUp(): void
    {
        parent::setUp();

        $this->iri = new IRI('https://www.example.com');
        $this->loader = new FileGetContentsLoader;
    }

    public function tearDown(): void
    {
        unset($iri);
        unset($this->loader);

        if (null !== $this->previousCwd) {
            chdir($this->previousCwd);
        }

        if (null !== $this->tempDir) {
            $this->removeDirectory($this->tempDir);
        }

        parent::tearDown();
    }

    public function testParseLinkHeadersExactsValues()
    {
        $headers = array(
            '<https://www.example.com>; param1=foo; param2="bar";',
        );

        $parsed = $this->loader->parseLinkHeaders($headers, $this->iri);

        $this->assertEquals('https://www.example.com', $parsed[0]['uri']);
        $this->assertEquals('foo', $parsed[0]['param1']);
        $this->assertEquals('bar', $parsed[0]['param2']);
    }

    public function testParseLinkHeadersTrimsValues()
    {
        $headers = array(
            '< https://www.example.com  >; param1= foo ; param2=" bar ";',
        );

        $parsed = $this->loader->parseLinkHeaders($headers, $this->iri);

        $this->assertEquals('https://www.example.com', $parsed[0]['uri']);
        $this->assertEquals('foo', $parsed[0]['param1']);
        $this->assertEquals('bar', $parsed[0]['param2']);
    }

    public function testParseLinkHeadersWithMultipleHeaders()
    {
        $headers = array(
            '<https://www.example.com>; param1=foo; param2=bar;',
            '<https://www.example.org>; param1=fizz; param2=buzz;',
        );

        $parsed = $this->loader->parseLinkHeaders($headers, $this->iri);

        $this->assertCount(2, $parsed);
    }

    public function testParseLinkHeadersWithMultipleLinks()
    {
        $headers = array(
            '<https://www.example.com>; param1=foo; param2=bar;, '
                . '<https://www.example.org>; param1=fizz; param2=buzz;'
        );

        $parsed = $this->loader->parseLinkHeaders($headers, $this->iri);

        $this->assertCount(2, $parsed);
        $this->assertEquals('https://www.example.com', $parsed[0]['uri']);
        $this->assertEquals('https://www.example.org', $parsed[1]['uri']);
    }

    public function testParseLinkHeadersConvertsRelativeLinksToAbsolute()
    {
        $headers = array('</foo/bar>;');
        $parsed = $this->loader->parseLinkHeaders($headers, $this->iri);
        $this->assertEquals('https://www.example.com/foo/bar', $parsed[0]['uri']);
    }

    /**
     * By default, a local document's URL is the path as passed (no absolute
     * IRI), and relative references are resolved relative to it; see
     * testLocalFileGetsAbsoluteFileUrl() for the JSON-LD behaviour
     *
     * Legacy behaviour (group "legacy"): deviates from the JSON-LD
     * specification, kept for backward compatibility in 1.x. Reconsider
     * for the next major version.
     */
    #[Group('legacy')]
    public function testLocalFilePathIsDocumentUrlByDefault(): void
    {
        $dir = $this->createDocuments();

        $path = $dir . '/a b/ü dir/doc.jsonld';
        $this->assertSame($path, $this->loader->loadDocument($path)->documentUrl);

        $this->changeDirectory($dir);
        $this->assertSame('a b/ü dir/doc.jsonld', $this->loader->loadDocument('a b/ü dir/doc.jsonld')->documentUrl);

        $expanded = JsonLD::expand('a b/ü dir/doc.jsonld');
        $this->assertSame('a b/x', $expanded[0]->{'@id'});
        $this->assertSame('v', $expanded[0]->{'http://example.com/vocab#term'}[0]->{'@value'});

        $compacted = JsonLD::compact('a b/ü dir/doc.jsonld', (object) array());
        $this->assertSame('a b/x', $compacted->{'@id'}, 'IRIs are not compacted against a relative path');
    }

    /**
     * If enabled, a local document's URL is its absolute file: URL
     * (percent-encoded), so that it is a valid base IRI
     */
    public function testLocalFileGetsAbsoluteFileUrl(): void
    {
        $path = $this->createDocuments() . '/a b/ü dir/doc.jsonld';

        $document = $this->fileUrlLoader()->loadDocument($path);

        $this->assertSame($this->fileUrl('/a%20b/%C3%BC%20dir/doc.jsonld'), $document->documentUrl);
    }

    public function testRelativeFilePathIsResolvedAgainstWorkingDirectory(): void
    {
        $this->changeDirectory($this->createDocuments());

        $this->assertSame(
            $this->fileUrl('/a%20b/%C3%BC%20dir/doc.jsonld'),
            $this->fileUrlLoader()->loadDocument('a b/ü dir/doc.jsonld')->documentUrl
        );
        $this->assertSame(
            $this->fileUrl('/a%20b/%C3%BC%20dir/doc.jsonld'),
            $this->fileUrlLoader()->loadDocument('./a b/../a b/ü dir/doc.jsonld')->documentUrl,
            'Dot segments are removed'
        );
    }

    /**
     * Symbolic links are not resolved: relative references are relative
     * to the path as given
     */
    public function testSymbolicLinkIsNotResolved(): void
    {
        $dir = $this->createDocuments();
        if (false === @symlink($dir . '/a b/ü dir/doc.jsonld', $dir . '/link.jsonld')) {
            $this->markTestSkipped('Symbolic links are not supported here.');
        }

        $this->assertSame($this->fileUrl('/link.jsonld'), $this->fileUrlLoader()->loadDocument($dir . '/link.jsonld')->documentUrl);
    }

    /**
     * Relative IRIs and a relative context reference in a local document
     * are resolved against its file: URL; the context is loaded from that
     * (percent-encoded) URL
     */
    public function testRelativeReferencesInLocalDocument(): void
    {
        $this->changeDirectory($this->createDocuments());

        $options = array('documentLoader' => $this->fileUrlLoader(), 'compactToRelative' => true);

        $expanded = JsonLD::expand('a b/ü dir/doc.jsonld', $options);

        $this->assertSame($this->fileUrl('/a%20b/x'), $expanded[0]->{'@id'});
        $this->assertSame('v', $expanded[0]->{'http://example.com/vocab#term'}[0]->{'@value'});

        $compacted = JsonLD::compact('a b/ü dir/doc.jsonld', (object) array(), $options);
        $this->assertSame('../x', $compacted->{'@id'}, 'Compaction relativizes against the same URL');
    }

    public function testFileUrlIsLoaded(): void
    {
        $url = $this->fileUrl('/a%20b/%C3%BC%20dir/doc.jsonld', $this->createDocuments());

        $document = $this->loader->loadDocument($url);

        $this->assertSame($url, $document->documentUrl);
        $this->assertSame('ctx.jsonld', $document->document->{'@context'});
    }

    /**
     * A data: URL has no location to resolve relative IRIs against
     */
    public function testDataUrlHasNoDocumentUrl(): void
    {
        $document = $this->loader->loadDocument('data:application/json,' . rawurlencode('{ "@id": "x" }'));

        $this->assertNull($document->documentUrl);
        $this->assertSame('x', $document->document->{'@id'});
    }

    /**
     * A JSON-LD document passed as string has no URL; the document text
     * itself was used as document URL (and thus as base IRI) before
     */
    public function testJsonTextHasNoDocumentUrl(): void
    {
        $this->assertNull($this->loader->loadDocument('{ "@id": "x" }')->documentUrl);
        $this->assertNull($this->loader->loadDocument(' [ { "@id": "x" } ]')->documentUrl);
    }

    public static function invalidLocations(): array
    {
        return array(
            'null' => array(null),
            'empty string' => array(''),
            'whitespace' => array('  '),
            'null byte' => array("doc\0.jsonld"),
            'percent-encoded null byte in a file URL' => array('file:///tmp/doc%00.jsonld'),
            'missing file' => array('/does/not/exist.jsonld'),
        );
    }

    /**
     * Invalid locations raise a JsonLdException (no PHP warning, deprecation
     * or ValueError)
     */
    #[DataProvider('invalidLocations')]
    public function testInvalidLocationIsRejected(?string $location): void
    {
        $this->expectException(JsonLdException::class);

        $this->loader->loadDocument($location);
    }

    /**
     * Creates "a b/ü dir/doc.jsonld" and "a b/ü dir/ctx.jsonld" in a new
     * temporary directory
     *
     * @return string The temporary directory.
     */
    private function createDocuments(): string
    {
        $this->tempDir = sys_get_temp_dir() . '/jsonld-loader-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/a b/ü dir', 0777, true);

        file_put_contents(
            $this->tempDir . '/a b/ü dir/doc.jsonld',
            '{ "@context": "ctx.jsonld", "@id": "../x", "term": "v" }'
        );
        file_put_contents(
            $this->tempDir . '/a b/ü dir/ctx.jsonld',
            '{ "@context": { "term": "http://example.com/vocab#term" } }'
        );

        return $this->tempDir;
    }

    /**
     * The file: URL of a path in the temporary directory
     *
     * @param string      $encodedPath The percent-encoded path relative to the directory.
     * @param string|null $dir         The directory; defaults to the temporary directory.
     */
    private function fileUrl(string $encodedPath, ?string $dir = null): string
    {
        $dir = (null === $dir) ? $this->tempDir : $dir;

        return 'file://' . implode('/', array_map('rawurlencode', explode('/', $dir))) . $encodedPath;
    }

    private function fileUrlLoader(): FileGetContentsLoader
    {
        return new FileGetContentsLoader(true);
    }

    private function changeDirectory(string $dir): void
    {
        $this->previousCwd = getcwd();
        chdir($dir);
    }

    private function removeDirectory(string $dir): void
    {
        foreach (scandir($dir) as $entry) {
            if (('.' === $entry) || ('..' === $entry)) {
                continue;
            }

            $path = $dir . '/' . $entry;
            if (is_dir($path) && (false === is_link($path))) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
