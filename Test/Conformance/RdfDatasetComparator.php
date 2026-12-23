<?php

/*
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ML\JsonLD\Test\Conformance;

/**
 * Compares two RDF datasets in N-Quads syntax for isomorphism
 *
 * Two datasets are isomorphic if they are equal after a bijective renaming of
 * their blank nodes. This class deliberately does not use the library's own
 * N-Quads parser, as that parser is part of what is being tested.
 *
 * Terms are normalized before comparison: escape sequences in literals and
 * IRIs are resolved and language tags are lowercased.
 *
 * @see https://www.w3.org/TR/rdf11-concepts/#dfn-dataset-isomorphism
 */
class RdfDatasetComparator
{
    /** Maximum number of blank node mappings tried before giving up */
    const MAX_ATTEMPTS = 100000;

    /**
     * Checks whether two N-Quads documents describe isomorphic datasets
     *
     * @param string $expected The expected N-Quads document.
     * @param string $actual   The actual N-Quads document.
     *
     * @return bool True if the datasets are isomorphic; otherwise false.
     */
    public static function isIsomorphic($expected, $actual)
    {
        $expected = self::parse($expected);
        $actual = self::parse($actual);

        if (count($expected) !== count($actual)) {
            return false;
        }

        $expectedColors = self::colorBlankNodes($expected);
        $actualColors = self::colorBlankNodes($actual);

        $expectedHistogram = array_count_values($expectedColors);
        $actualHistogram = array_count_values($actualColors);
        ksort($expectedHistogram);
        ksort($actualHistogram);

        if ($expectedHistogram !== $actualHistogram) {
            return false;
        }

        // Group the actual blank nodes by color; only nodes of the same color can be mapped to each other
        $candidates = array();
        foreach ($actualColors as $node => $color) {
            $candidates[$color][] = $node;
        }

        // Try the blank nodes with the fewest candidates first
        $nodes = array_keys($expectedColors);
        usort($nodes, function ($a, $b) use ($expectedColors, $expectedHistogram) {
            return $expectedHistogram[$expectedColors[$a]] - $expectedHistogram[$expectedColors[$b]];
        });

        $expectedSet = array_fill_keys(self::serialize($expected), true);
        $attempts = 0;

        return self::findMapping($nodes, 0, array(), array(), $expectedColors, $candidates, $actual, $expectedSet, $attempts);
    }

    /**
     * Normalizes an N-Quads document into a sorted, duplicate-free list of
     * canonical quad strings (useful for diffs)
     *
     * @param string $nquads The N-Quads document.
     *
     * @return string[] The canonical quads.
     */
    public static function normalize($nquads)
    {
        $quads = self::serialize(self::parse($nquads));
        sort($quads);

        return $quads;
    }

    /**
     * Searches for a bijective blank node mapping by backtracking
     */
    private static function findMapping(
        array $nodes,
        $index,
        array $mapping,
        array $used,
        array $expectedColors,
        array $candidates,
        array $actual,
        array $expectedSet,
        &$attempts
    ) {
        if ($index === count($nodes)) {
            $attempts++;

            // $mapping maps expected to actual nodes; apply the inverse to the actual dataset
            $inverse = array_flip($mapping);
            foreach (self::serialize($actual, $inverse) as $quad) {
                if (false === isset($expectedSet[$quad])) {
                    return false;
                }
            }

            return true;
        }

        $node = $nodes[$index];

        foreach ($candidates[$expectedColors[$node]] as $candidate) {
            if (isset($used[$candidate])) {
                continue;
            }

            if ($attempts > self::MAX_ATTEMPTS) {
                return false;
            }

            $mapping[$node] = $candidate;
            $used[$candidate] = true;

            if (self::findMapping(
                $nodes,
                $index + 1,
                $mapping,
                $used,
                $expectedColors,
                $candidates,
                $actual,
                $expectedSet,
                $attempts
            )) {
                return true;
            }

            unset($used[$candidate]);
        }

        return false;
    }

    /**
     * Assigns each blank node a color (hash) derived from the structure
     * around it, refined until the partition is stable
     *
     * @param array $quads The parsed quads.
     *
     * @return array<string, string> Blank node label => color.
     */
    private static function colorBlankNodes(array $quads)
    {
        $colors = array();
        foreach ($quads as $quad) {
            foreach ($quad as $term) {
                if (self::isBlankNode($term)) {
                    $colors[$term] = '';
                }
            }
        }

        $distinct = 1;

        for ($round = 0; $round <= count($colors); $round++) {
            $signatures = array_fill_keys(array_keys($colors), array());

            foreach ($quads as $quad) {
                foreach (array_unique(array_filter($quad, array(__CLASS__, 'isBlankNode'))) as $node) {
                    $parts = array();
                    foreach ($quad as $term) {
                        if ($term === $node) {
                            $parts[] = '@self';
                        } elseif (self::isBlankNode($term)) {
                            $parts[] = '@' . $colors[$term];
                        } else {
                            $parts[] = $term;
                        }
                    }
                    $signatures[$node][] = implode(' ', $parts);
                }
            }

            $newColors = array();
            foreach ($signatures as $node => $signature) {
                sort($signature);
                $newColors[$node] = md5($colors[$node] . "\n" . implode("\n", $signature));
            }

            $colors = $newColors;
            $newDistinct = count(array_unique($colors));

            if ($newDistinct === $distinct && $round > 0) {
                break;
            }

            $distinct = $newDistinct;
        }

        return $colors;
    }

    /**
     * Serializes parsed quads to canonical strings, optionally renaming blank nodes
     *
     * @param array $quads   The parsed quads.
     * @param array $rename  Blank node label => new label.
     *
     * @return string[] The canonical quads.
     */
    private static function serialize(array $quads, array $rename = array())
    {
        $result = array();
        foreach ($quads as $quad) {
            foreach ($quad as &$term) {
                if (isset($rename[$term])) {
                    $term = $rename[$term];
                }
            }
            unset($term);

            $result[] = implode(' ', $quad);
        }

        return $result;
    }

    /**
     * Parses an N-Quads document into a duplicate-free list of quads
     *
     * @param string $nquads The N-Quads document.
     *
     * @return array List of [subject, predicate, object, graph] with normalized terms.
     */
    private static function parse($nquads)
    {
        $term = '<(?:[^>\\\\]|\\\\.)*>|_:[^\s]+|"(?:[^"\\\\]|\\\\.)*"(?:@[a-zA-Z]+(?:-[a-zA-Z0-9]+)*|\^\^<(?:[^>\\\\]|\\\\.)*>)?';
        $quads = array();

        foreach (preg_split('/\r\n|\n|\r/', $nquads) as $line) {
            $line = trim($line);

            if ('' === $line || '#' === $line[0]) {
                continue;
            }

            if (false === preg_match_all("/$term/", $line, $matches) || count($matches[0]) < 3) {
                throw new \InvalidArgumentException("Unable to parse N-Quads line: $line");
            }

            $terms = array_map(array(__CLASS__, 'normalizeTerm'), $matches[0]);
            if (3 === count($terms)) {
                $terms[] = '';
            }

            $quads[implode(' ', $terms)] = $terms;
        }

        return array_values($quads);
    }

    /**
     * Normalizes a single N-Quads term
     */
    private static function normalizeTerm($term)
    {
        if ('<' === $term[0]) {
            return '<' . self::unescape(substr($term, 1, -1)) . '>';
        }

        if ('"' === $term[0]) {
            $end = strrpos($term, '"');
            $value = self::unescape(substr($term, 1, $end - 1));
            $suffix = substr($term, $end + 1);

            if ('' !== $suffix && '@' === $suffix[0]) {
                $suffix = strtolower($suffix);
            } elseif ('' !== $suffix) {
                $suffix = '^^<' . self::unescape(substr($suffix, 3, -1)) . '>';
            }

            // A literal without datatype is an xsd:string
            if ('^^<http://www.w3.org/2001/XMLSchema#string>' === $suffix) {
                $suffix = '';
            }

            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . $suffix;
        }

        return $term;
    }

    /**
     * Resolves N-Quads escape sequences (ECHAR and UCHAR)
     */
    private static function unescape($value)
    {
        return preg_replace_callback(
            '/\\\\(?:u([0-9A-Fa-f]{4})|U([0-9A-Fa-f]{8})|(.))/s',
            function ($match) {
                if (isset($match[3]) && '' !== $match[3]) {
                    $map = array('t' => "\t", 'b' => "\x08", 'n' => "\n", 'r' => "\r", 'f' => "\f",
                        '"' => '"', "'" => "'", '\\' => '\\');

                    return isset($map[$match[3]]) ? $map[$match[3]] : '\\' . $match[3];
                }

                $codepoint = hexdec(('' !== $match[1]) ? $match[1] : $match[2]);

                return mb_chr($codepoint, 'UTF-8');
            },
            $value
        );
    }

    /**
     * Checks whether a (normalized) term is a blank node
     */
    private static function isBlankNode($term)
    {
        return is_string($term) && 0 === strncmp($term, '_:', 2);
    }
}
