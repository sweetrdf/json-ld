<?php

/*
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ML\JsonLD\Test\Conformance;

use ML\JsonLD\DocumentLoaderInterface;
use ML\JsonLD\Exception\JsonLdException;
use ML\JsonLD\FileGetContentsLoader;

/**
 * Document loader for running the W3C test suites offline
 *
 * Requests for https://w3c.github.io/ are redirected to a local web server
 * (see router.php) which serves Test/Fixtures/w3c/ and emulates the HTTP
 * behaviour the tests expect. The actual loading, including the processing
 * of HTTP headers, is done by the library's FileGetContentsLoader, so that
 * it is tested as well. URLs in the result are mapped back, so that the
 * processor only ever sees the original URLs.
 *
 * Every other URL is refused, so that no test depends on network access.
 */
class DocumentLoader implements DocumentLoaderInterface
{
    /** The public location of the test suites */
    const PUBLIC_BASE = 'https://w3c.github.io/';

    /** @var string The base URL of the local web server, e.g. http://localhost:8091/ */
    private $localBase;

    /** @var FileGetContentsLoader */
    private $loader;

    /**
     * Constructor
     *
     * @param string $localBase The base URL of the local web server.
     */
    public function __construct($localBase)
    {
        $this->localBase = rtrim($localBase, '/') . '/';
        $this->loader = new FileGetContentsLoader();
    }

    /**
     * {@inheritdoc}
     */
    public function loadDocument($url)
    {
        $input = trim($url);

        // raw JSON is passed through
        if (isset($input[0]) && (('{' === $input[0]) || ('[' === $input[0]))) {
            return $this->loader->loadDocument($url);
        }

        if (0 !== strpos($url, self::PUBLIC_BASE)) {
            throw new JsonLdException(
                JsonLdException::LOADING_DOCUMENT_FAILED,
                sprintf('Refusing to load "%s": the W3C test suites are run offline.', $url)
            );
        }

        $document = $this->loader->loadDocument($this->toLocal($url));
        $document->documentUrl = $this->toPublic($document->documentUrl);
        $document->contextUrl = $this->toPublic($document->contextUrl);

        return $document;
    }

    /**
     * Maps a public URL to the local web server
     */
    public function toLocal($url)
    {
        return $this->localBase . substr($url, strlen(self::PUBLIC_BASE));
    }

    /**
     * Maps a URL of the local web server back to the public URL
     */
    public function toPublic($url)
    {
        if (is_string($url) && (0 === strpos($url, $this->localBase))) {
            return self::PUBLIC_BASE . substr($url, strlen($this->localBase));
        }

        return $url;
    }
}
