<?php

/**
 * This file is part of the Phalcon Framework.
 *
 * (c) Phalcon Team <team@phalcon.io>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Phalcon\Tests\Unit\Http\Request;

use Phalcon\Tests\Support\Page\Http;
use Phalcon\Tests\Unit\Http\Helper\AbstractHttpBase;
use PHPUnit\Framework\Attributes\DataProvider;

use function file_put_contents;
use function json_encode;

final class GetJsonRawBodyTest extends AbstractHttpBase
{
    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function getScalarExamples(): array
    {
        return [
            'null'         => ['null', null],
            'int'          => ['123', 123],
            'float'        => ['1.5', 1.5],
            'string'       => ['"text"', 'text'],
            'empty string' => ['""', ''],
        ];
    }

    /**
     * @author Phalcon Team <team@phalcon.io>
     * @since  2020-03-17
     */
    public function testHttpRequestGetJsonRawBody(): void
    {
        $this->registerStream();

        $input = json_encode(
            [
                'fruit'    => 'orange',
                'quantity' => '4',
            ]
        );

        file_put_contents(Http::STREAM, $input);

        $request = $this->getRequestObject();

        $expected = json_decode($input, true);
        $actual   = $request->getJsonRawBody(true);
        $this->assertSame($expected, $actual);

        $this->unregisterStream();
    }

    /**
     * @author Phalcon Team <team@phalcon.io>
     * @since  2020-03-17
     */
    public function testHttpRequestGetJsonRawBodyEmpty(): void
    {
        // Empty
        $request = $this->getRequestObject();
        $actual  = $request->getRawBody();
        $this->assertEmpty($actual);
    }

    /**
     * @issue  https://github.com/phalcon/phalcon/issues/930
     * @author Phalcon Team <team@phalcon.io>
     * @since  2026-12-07
     */
    #[DataProvider('getScalarExamples')]
    public function testHttpRequestGetJsonRawBodyScalar(
        string $input,
        mixed $expected
    ): void {
        $this->registerStream();

        file_put_contents(Http::STREAM, $input);

        $request = $this->getRequestObject();

        $actual = $request->getJsonRawBody(true);
        $this->assertSame($expected, $actual);

        $this->unregisterStream();
    }
}
