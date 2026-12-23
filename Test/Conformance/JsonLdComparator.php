<?php

/*
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ML\JsonLD\Test\Conformance;

/**
 * Implements the "JSON-LD object comparison" of the W3C JSON-LD test suite
 *
 * Instead of comparing two documents directly, both are brought into a
 * canonical form, so that a failing comparison results in a readable diff:
 *
 *   - object members are sorted by key,
 *   - arrays are sorted, except values of `@list`,
 *   - language tags are lowercased (as the expected results use lowercase),
 *   - integral floating point numbers are converted to integers (`1.0`
 *     and `1` are the same JSON number).
 *
 * @see https://w3c.github.io/json-ld-api/tests/#json-ld-object-comparison
 */
class JsonLdComparator
{
    /**
     * Brings a JSON structure into its canonical form
     *
     * @param mixed       $element The JSON structure.
     * @param string|null $key     The key whose value the element is.
     *
     * @return mixed The canonical form.
     */
    public static function canonicalize($element, $key = null)
    {
        if (is_object($element)) {
            $result = array();
            foreach (get_object_vars($element) as $memberKey => $value) {
                $result[$memberKey] = self::canonicalize($value, (string) $memberKey);
            }
            ksort($result, SORT_STRING);

            return (object) $result;
        }

        if (is_array($element)) {
            $result = array();
            foreach ($element as $item) {
                $result[] = self::canonicalize($item, $key);
            }

            if ('@list' !== $key) {
                usort($result, function ($a, $b) {
                    return strcmp(self::encode($a), self::encode($b));
                });
            }

            return $result;
        }

        if (('@language' === $key) && is_string($element)) {
            return strtolower($element);
        }

        if (is_float($element) && is_finite($element) && (floor($element) === $element) &&
            (abs($element) < PHP_INT_MAX)) {
            return (int) $element;
        }

        return $element;
    }

    /**
     * Encodes a canonical JSON structure as a string
     *
     * @param mixed $element The canonical JSON structure.
     *
     * @return string The encoded structure.
     */
    public static function encode($element)
    {
        return json_encode($element, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
