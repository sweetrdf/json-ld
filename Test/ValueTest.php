<?php

/*
 * (c) Markus Lanthaler <mail@markus-lanthaler.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ML\JsonLD\Test;

use InvalidArgumentException;
use ML\JsonLD\LanguageTaggedString;
use ML\JsonLD\RdfConstants;
use ML\JsonLD\TypedValue;
use ML\JsonLD\Value;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test LanguageTaggedString and TypedValue
 *
 * @author Markus Lanthaler <mail@markus-lanthaler.com>
 */
class ValueTest extends TestCase
{
    /**
     * Tests LanguageTaggedString
     */
    public function testLanguageTaggedString()
    {
        $string1 = new LanguageTaggedString('', '');
        $this->assertSame('', $string1->getValue(), 'string1 value');
        $this->assertSame('', $string1->getLanguage(), 'string1 language');

        $string2 = new LanguageTaggedString('wert', 'de');
        $this->assertSame('wert', $string2->getValue(), 'string2 value');
        $this->assertSame('de', $string2->getLanguage(), 'string2 language');

        $string3 = new LanguageTaggedString('value', 'en');
        $this->assertSame('value', $string3->getValue(), 'string3 value');
        $this->assertSame('en', $string3->getLanguage(), 'string3 language');
    }

    /**
     * Tests LanguageTaggedString with an invalid value
     */
    public function testLanguageTaggedStringInvalidValue()
    {
        $this->expectException(InvalidArgumentException::class);

        $string1 = new LanguageTaggedString('value', 'language');
        $string1->setValue(1);
    }

    /**
     * Tests LanguageTaggedString with an invalid language
     */
    public function testLanguageTaggedStringInvalidLanguage()
    {
        $this->expectException(InvalidArgumentException::class);

        $string1 = new LanguageTaggedString('value', 'language');
        $string1->setLanguage(null);
    }

    /**
     * Tests TypedValue
     */
    public function testTypedValue()
    {
        $value1 = new TypedValue('', '');
        $this->assertSame('', $value1->getValue(), 'string1 value');
        $this->assertSame('', $value1->getType(), 'string1 type');

        $value2 = new TypedValue('wert', 'http://example.com/type1');
        $this->assertSame('wert', $value2->getValue(), 'string2 value');
        $this->assertSame('http://example.com/type1', $value2->getType(), 'string2 type');

        $value3 = new TypedValue('value', 'http://example.com/type2');
        $this->assertSame('value', $value3->getValue(), 'string3 value');
        $this->assertSame('http://example.com/type2', $value3->getType(), 'string3 type');
    }

    /**
     * Tests TypedValue with an invalid value
     */
    public function testTypedValueInvalidValue()
    {
        $this->expectException(InvalidArgumentException::class);

        $value1 = new LanguageTaggedString('value', 'language');
        $value1->setValue(1);
    }

    /**
     * Tests TypedValue with an invalid type
     */
    public function testTypedValueInvalidLanguage()
    {
        $this->expectException(InvalidArgumentException::class);

        $value1 = new TypedValue('value', 'http://example.com/type');
        $value1->setType(1);
    }

    /**
     * Tests TypedValue with an invalid type
     */
    public function testEquals()
    {
        $string1a = new LanguageTaggedString('value', 'en');
        $string1b = new LanguageTaggedString('value', 'en');
        $string2 = new LanguageTaggedString('value', 'de');
        $string3 = new LanguageTaggedString('wert', 'en');

        $this->assertTrue($string1a->equals($string1b), 's1a == s1b?');
        $this->assertFalse($string1a->equals($string2), 's1a == s2?');
        $this->assertFalse($string1a->equals($string3), 's1a == s3?');
        $this->assertFalse($string1b->equals($string2), 's1b == s2?');
        $this->assertFalse($string1b->equals($string3), 's1b == s3?');
        $this->assertFalse($string2->equals($string3), 's2 == s3?');


        $typed1a = new TypedValue('value', 'http://example.com/type1');
        $typed1b = new TypedValue('value', 'http://example.com/type1');
        $typed2 = new TypedValue('value', 'http://example.com/type2');
        $typed3 = new TypedValue('wert', 'http://example.com/type1');

        $this->assertTrue($typed1a->equals($typed1b), 't1a == t1b?');
        $this->assertFalse($typed1a->equals($typed2), 't1a == t2?');
        $this->assertFalse($typed1a->equals($typed3), 't1a == t3?');
        $this->assertFalse($typed1b->equals($typed2), 't1b == t2?');
        $this->assertFalse($typed1b->equals($typed3), 't1b == t3?');
        $this->assertFalse($typed2->equals($typed3), 't2 == t3?');

        $string4 = new LanguageTaggedString('', '');
        $typed4 = new TypedValue('', '');

        $this->assertFalse($string4->equals($typed4), 's4 == t4');
        $this->assertFalse($typed4->equals($string4), 's4 == t4');
    }

    /**
     * Tests that integral numbers beyond the int range are converted without
     * a lossy (and, as of PHP 8.5, warning) cast to int: below 1e21 to
     * xsd:integer, from 1e21 on to xsd:double (as in JSON-LD 1.1)
     */
    public function testLargeIntegralNumberToTypedValue()
    {
        set_error_handler(function ($severity, $message) {
            throw new \ErrorException($message, 0, $severity);
        });

        try {
            $cases = array(
                array(1e19, '10000000000000000000', RdfConstants::XSD_INTEGER),
                array(-0.0, '0', RdfConstants::XSD_INTEGER),
                array(1e21, '1.0E21', RdfConstants::XSD_DOUBLE),
            );

            foreach ($cases as list($number, $lexical, $type)) {
                $value = Value::fromJsonLd((object) array('@value' => $number));

                $this->assertSame($lexical, $value->getValue());
                $this->assertSame($type, $value->getType());
            }
        } finally {
            restore_error_handler();
        }
    }

    public static function nativeTypeConversions(): array
    {
        $integer = RdfConstants::XSD_INTEGER;
        $double = RdfConstants::XSD_DOUBLE;
        $boolean = RdfConstants::XSD_BOOLEAN;

        return array(
            'integer' => array('42', $integer, 42),
            'integer with sign and leading zeros' => array('-007', $integer, -7),
            'largest integer' => array((string) PHP_INT_MAX, $integer, PHP_INT_MAX),
            'integer exceeding the native range' => array('99999999999999999999', $integer, null),
            'invalid integer sign' => array('|5', $integer, null),
            'double' => array('1.5E3', $double, 1500.0),
            'double without integer part' => array('.5', $double, 0.5),
            'double exceeding the native range' => array('0.1e999999999999999', $double, null),
            'double INF' => array('INF', $double, null),
            'double NaN' => array('NaN', $double, null),
            'boolean' => array('true', $boolean, true),
            // JSON-LD 1.0 converts only "true" and "false" (1.1 also "1" and "0")
            'boolean 1' => array('1', $boolean, null),
        );
    }

    /**
     * Only valid lexical forms that can be represented as JSON number are
     * converted to native types, other values are kept as typed values
     * (before, numbers exceeding the native range were changed: INF, which
     * JSON cannot represent, or the largest integer)
     */
    #[DataProvider('nativeTypeConversions')]
    public function testNativeTypeConversion(string $lexicalForm, string $type, mixed $native): void
    {
        $result = (new TypedValue($lexicalForm, $type))->toJsonLd(true);

        if (null === $native) {
            $this->assertSame($lexicalForm, $result->{'@value'});
            $this->assertSame($type, $result->{'@type'});
        } else {
            $this->assertSame($native, $result->{'@value'});
            $this->assertObjectNotHasProperty('@type', $result);
        }
    }
}
