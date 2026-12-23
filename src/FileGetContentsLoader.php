<?php

/*
 * (c) Markus Lanthaler <mail@markus-lanthaler.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ML\JsonLD;

use ML\JsonLD\Exception\JsonLdException;
use ML\IRI\IRI;

/**
 * The FileGetContentsLoader loads remote documents by calling file_get_contents
 *
 * @author Markus Lanthaler <mail@markus-lanthaler.com>
 */
class FileGetContentsLoader implements DocumentLoaderInterface
{
    /**
     * Whether a local file path is converted to a file: URL; see the constructor
     */
    private bool $fileUrlsForLocalFiles = false;

    /**
     * Constructor
     *
     * @param bool $fileUrlsForLocalFiles If true, a document loaded from a
     *     local file path gets its absolute file: URL (e.g.
     *     file:///home/user/doc.jsonld) as document URL, i.e., as base IRI,
     *     as JSON-LD requires an absolute base IRI. Relative IRIs in the
     *     document then become file: IRIs, and compact() compacts IRIs to
     *     relative IRIs against it. If false (default, for backward
     *     compatibility), the document URL is the path as passed, and
     *     relative IRIs are resolved relative to that path.
     */
    public function __construct(bool $fileUrlsForLocalFiles = false)
    {
        $this->fileUrlsForLocalFiles = $fileUrlsForLocalFiles;
    }

    /**
     * {@inheritdoc}
     */
    public function loadDocument($url)
    {
        // null is treated as empty location (as before, when trim() turned it into "")
        return $this->load($url ?? '', array());
    }

    /**
     * Load a document, following alternate links
     *
     * @param string   $url                The URL, file path or JSON text.
     * @param string[] $followedAlternates The alternate links followed so far
     *                                     (to detect a cycle).
     *
     * @return RemoteDocument The loaded document.
     *
     * @throws JsonLdException
     */
    private function load(string $url, array $followedAlternates): RemoteDocument
    {
        $input = trim($url);
        $isJsonText = isset($input[0]) && (('{' === $input[0]) || ('[' === $input[0]));

        // otherwise the input is a URL or file path: retrieve it
        if (false === $isJsonText) {
            if ('' === $input) {
                throw new JsonLdException(
                    JsonLdException::LOADING_DOCUMENT_FAILED,
                    'Unable to load a document from an empty URL or path.'
                );
            }

            // checked before any file system function, which may throw a
            // ValueError for it (e.g. is_file() since PHP 8.6)
            if (false !== strpos($input, "\0")) {
                throw new JsonLdException(
                    JsonLdException::LOADING_DOCUMENT_FAILED,
                    'Unable to load a document from a URL or path containing a null byte.'
                );
            }

            $remoteDocument = new RemoteDocument($this->toDocumentUrl($url));
            $location = $this->toLocation($url);

            if (function_exists('http_clear_last_response_headers')) {
                http_clear_last_response_headers();
            }

            $streamContextOptions = array(
              'method'  => 'GET',
              'header'  => "Accept: application/ld+json, application/json; q=0.9, */*; q=0.1\r\n"
                           . "User-Agent: lanthaler JsonLD\r\n",
              'timeout' => Processor::REMOTE_TIMEOUT
            );

            $context = stream_context_create(array(
                'http' => $streamContextOptions,
                'https' => $streamContextOptions
            ));

            stream_context_set_params($context, array('notification' =>
                function ($code, $severity, $msg, $msgCode, $bytesTx, $bytesMax) use (&$remoteDocument) {
                    if ($code === STREAM_NOTIFY_MIME_TYPE_IS) {
                        $remoteDocument->mediaType = $msg;
                    } elseif ($code === STREAM_NOTIFY_REDIRECTED) {
                        // $msg is the Location header, which may be a relative URL
                        $remoteDocument->documentUrl = (string) (new IRI($remoteDocument->documentUrl))->resolve($msg);
                        $remoteDocument->mediaType = null;
                    }
                }
            ));

            try {
                $input = @file_get_contents($location, false, $context);
            } catch (\ValueError $e) {
                // e.g. a file: URL whose path decodes to a null byte (%00)
                throw new JsonLdException(
                    JsonLdException::LOADING_DOCUMENT_FAILED,
                    sprintf('Unable to load the remote document "%s": %s', $url, $e->getMessage())
                );
            }

            // the headers of all responses, i.e., including those of redirects
            $httpResponseHeader = null;
            if (function_exists('http_get_last_response_headers')) {
                $httpResponseHeader = http_get_last_response_headers();
            } elseif (isset($http_response_header)) {
                // PHP < 8.4; read with ?? as PHP 8.5 deprecates reading this variable directly
                $httpResponseHeader = $http_response_header ?? null;
            }

            if (false === $input) {
                throw new JsonLdException(
                    JsonLdException::LOADING_DOCUMENT_FAILED,
                    sprintf('Unable to load the remote document "%s".', $url),
                    $httpResponseHeader
                );
            }

            // Extract the HTTP Link headers of the final response
            $linkHeaderValues = array();
            foreach ($this->finalResponseHeaders($httpResponseHeader) as $header) {
                if (0 === strncasecmp($header, 'Link:', 5)) {
                    $linkHeaderValues[] = substr($header, 5);
                }
            }

            // relative to the final URL, i.e., after redirects
            $linkHeaderValues = $this->parseLinkHeaders($linkHeaderValues, new IRI($remoteDocument->documentUrl));

            $contextLinkHeaders = array_values(array_filter($linkHeaderValues, function ($link) {
                return $this->hasLinkRelation($link, 'http://www.w3.org/ns/json-ld#context');
            }));

            if (count($contextLinkHeaders) === 1) {
                $remoteDocument->contextUrl = $contextLinkHeaders[0]['uri'];
            } elseif (count($contextLinkHeaders) > 1) {
                throw new JsonLdException(
                    JsonLdException::MULTIPLE_CONTEXT_LINK_HEADERS,
                    'Found multiple contexts in HTTP Link headers',
                    $httpResponseHeader
                );
            }

            // If we got a media type, we verify it
            if ($remoteDocument->mediaType) {
                // Drop any media type parameters such as profiles
                if (false !== ($pos = strpos($remoteDocument->mediaType, ';'))) {
                    $remoteDocument->mediaType = substr($remoteDocument->mediaType, 0, $pos);
                }

                $remoteDocument->mediaType = trim($remoteDocument->mediaType);

                // media types are case-insensitive
                $mediaType = strtolower($remoteDocument->mediaType);
                $isJson = ('application/json' === $mediaType) || str_ends_with($mediaType, '+json');

                if (false === $isJson) {
                    // A document that is not JSON may offer JSON-LD in an alternate
                    // link (this is what schema.org does); not followed for JSON
                    // documents, as defined by the LoadDocumentCallback of the
                    // JSON-LD 1.1 Processing Algorithms and API
                    $altLinkHeaders = array_values(array_filter($linkHeaderValues, function ($link) {
                        return $this->hasLinkRelation($link, 'alternate')
                            && isset($link['type']) && ('application/ld+json' === strtolower(trim($link['type'])));
                    }));

                    // The spec states 'A response MUST NOT contain more than one HTTP Link Header
                    // using the alternate link relation with type="application/ld+json"'
                    if (count($altLinkHeaders) === 1) {
                        $alternateUrl = $altLinkHeaders[0]['uri'];
                        if (in_array($alternateUrl, $followedAlternates, true)) {
                            throw new JsonLdException(
                                JsonLdException::LOADING_DOCUMENT_FAILED,
                                'The alternate links form a cycle',
                                $alternateUrl
                            );
                        }
                        $followedAlternates[] = $alternateUrl;

                        return $this->load($alternateUrl, $followedAlternates);
                    } elseif (count($altLinkHeaders) > 1) {
                        throw new JsonLdException(
                            JsonLdException::LOADING_DOCUMENT_FAILED,
                            'Received multiple alternate link headers'
                        );
                    }

                    throw new JsonLdException(
                        JsonLdException::LOADING_DOCUMENT_FAILED,
                        'Invalid media type',
                        $remoteDocument->mediaType
                    );
                }

                // The context Link header is ignored for JSON-LD documents
                if ('application/ld+json' === $mediaType) {
                    $remoteDocument->contextUrl = null;
                }
            }

            $remoteDocument->document = Processor::parse($input);

            return $remoteDocument;
        }

        // The input is the JSON-LD document itself, so there is no document URL
        // (which would otherwise become the base IRI)
        return new RemoteDocument(null, Processor::parse($input));
    }

    /**
     * Check whether a parsed Link header has a relation type
     *
     * The rel parameter is a space-separated list of relation types, which
     * are compared case-insensitively (RFC 8288).
     *
     * @param array  $link     A link as returned by parseLinkHeaders().
     * @param string $relation The relation type.
     *
     * @return bool True if the link has the relation type.
     */
    private function hasLinkRelation(array $link, string $relation): bool
    {
        if (!isset($link['rel']) || !is_string($link['rel'])) {
            return false;
        }

        $relations = preg_split('/\s+/', strtolower(trim($link['rel'])), -1, PREG_SPLIT_NO_EMPTY);

        return in_array(strtolower($relation), $relations, true);
    }

    /**
     * Select the headers of the final response
     *
     * After redirects, PHP returns the headers of all responses, each
     * starting with its status line ("HTTP/1.1 301 Moved Permanently").
     * Only the headers of the last response belong to the document.
     *
     * @param array|null $headers The headers of all responses.
     *
     * @return string[] The headers of the final response (without status line).
     */
    private function finalResponseHeaders(?array $headers): array
    {
        if (null === $headers) {
            return array();
        }

        $statusLine = -1;
        foreach ($headers as $i => $header) {
            if (0 === strncasecmp($header, 'HTTP/', 5)) {
                $statusLine = $i;
            }
        }

        return array_slice($headers, $statusLine + 1);
    }

    /**
     * Determine the document URL of a URL or file path to load
     *
     * The document URL is the base IRI of the loaded document. A file path
     * stays as passed, or becomes a file: URL if enabled (see the
     * constructor); symbolic links are not resolved, so relative references
     * are resolved relative to the path as given. Sources without a
     * location to resolve relative IRIs against (php: streams such as
     * php://stdin, and data: URLs) have no document URL.
     *
     * @param string $url The URL or file path as passed to loadDocument().
     *
     * @return string|null The document URL.
     *
     * @throws JsonLdException If a relative path cannot be made absolute.
     */
    private function toDocumentUrl(string $url): ?string
    {
        if ((false === strpos($url, '://')) && is_file($url)) {
            return $this->fileUrlsForLocalFiles ? $this->filePathToUrl($url) : $url;
        }

        $iri = new IRI($url);
        if (false === $iri->isAbsolute()) {
            return $url;
        }

        if (in_array(strtolower($iri->getScheme()), array('php', 'data'), true)) {
            return null;
        }

        return $url;
    }

    /**
     * Convert a (relative or absolute) file path to an absolute file: URL
     *
     * @param string $path The file path.
     *
     * @return string The file: URL.
     *
     * @throws JsonLdException If the current working directory is not available.
     */
    private function filePathToUrl(string $path): string
    {
        $windows = ('\\' === DIRECTORY_SEPARATOR);
        $prefix = '';   // the part that is not percent-encoded: a drive letter or a UNC host

        if ($windows) {
            $path = str_replace('\\', '/', $path);
        }

        if ('/' !== substr($path, 0, 1) && (false === ($windows && (1 === preg_match('~^[A-Za-z]:/~', $path))))) {
            $cwd = getcwd();
            if (false === $cwd) {
                throw new JsonLdException(
                    JsonLdException::LOADING_DOCUMENT_FAILED,
                    sprintf('Unable to determine the URL of "%s": the current working directory is not available.', $path)
                );
            }

            $path = rtrim($windows ? str_replace('\\', '/', $cwd) : $cwd, '/') . '/' . $path;
        }

        if ($windows && (1 === preg_match('~^([A-Za-z]:)(/.*)$~', $path, $match))) {
            $prefix = '/' . $match[1];      // C:/dir/file -> file:///C:/dir/file
            $path = $match[2];
        } elseif ($windows && (1 === preg_match('~^(//[^/]+)(/.*)?$~', $path, $match))) {
            $prefix = $match[1];            // //server/share/file -> file://server/share/file
            $path = isset($match[2]) ? $match[2] : '';
        }

        $path = implode('/', array_map('rawurlencode', explode('/', $path)));

        // resolving the path removes "." and ".." segments
        return (string) (new IRI('file:///'))->resolve($prefix . $path);
    }

    /**
     * Determine what to pass to file_get_contents() for a URL or file path
     *
     * file: URLs (e.g. those of relative references resolved against the
     * URL of a local document) are converted back to file paths, as PHP's
     * file wrapper does not decode percent-encoded characters.
     *
     * @param string $url The URL or file path as passed to loadDocument().
     *
     * @return string The location to pass to file_get_contents().
     */
    private function toLocation(string $url): string
    {
        if ((0 !== strncasecmp($url, 'file:', 5)) || is_file($url)) {
            return $url;
        }

        $iri = new IRI($url);
        $path = rawurldecode($iri->getPath());
        $host = $iri->getHost();

        if ((null !== $host) && ('' !== $host) && ('localhost' !== strtolower($host))) {
            return '//' . $host . $path;    // UNC path
        }

        if (1 === preg_match('~^/[A-Za-z]:/~', $path)) {
            return substr($path, 1);        // Windows drive letter
        }

        return $path;
    }

    /**
     * Parse HTTP Link headers
     *
     * @param array $values  An array of HTTP Link headers.
     * @param IRI   $baseIri The document's URL (used to expand relative URLs to absolutes).
     *
     * @return array A structured representation of the Link header values.
     *
     * @internal Do not use this method directly, it's only temporarily accessible for testing.
     */
    public function parseLinkHeaders(array $values, IRI $baseIri)
    {
        // Separate multiple links contained in a single header value
        for ($i = 0, $total = count($values); $i < $total; $i++) {
            if (strpos($values[$i], ',') !== false) {
                foreach (preg_split('/,(?=([^"]*"[^"]*")*[^"]*$)/', $values[$i]) as $v) {
                    $values[] = trim($v);
                }
                unset($values[$i]);
            }
        }

        $matches = array();
        $trimWhitespaceCallback = function ($str) {
            return trim($str, "\"'  \n\t");
        };

        // Split the header in key-value pairs
        $result = array();

        foreach ($values as $val) {
            $part = array();

            foreach (preg_split('/;(?=([^"]*"[^"]*")*[^"]*$)/', $val) as $kvp) {
                preg_match_all('/<[^>]+>|[^=]+/', $kvp, $matches);
                $pieces = array_map($trimWhitespaceCallback, $matches[0]);

                if (count($pieces) > 1) {
                    $part[$pieces[0]] = $pieces[1];
                } elseif (count($pieces) === 1) {
                    $part['uri'] = (string) $baseIri->resolve(trim($pieces[0], '<> '));
                }
            }

            if (!empty($part)) {
                $result[] = $part;
            }
        }

        return $result;
    }
}
