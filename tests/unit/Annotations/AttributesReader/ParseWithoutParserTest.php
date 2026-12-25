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

namespace Phalcon\Tests\Unit\Annotations\AttributesReader;

use Phalcon\Annotations\Adapter\Memory;
use Phalcon\Annotations\AttributesReader;
use Phalcon\Talon\PHPUnit\AbstractUnitTestCase;
use Phalcon\Talon\Talon;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

use function enum_exists;

final class ParseWithoutParserTest extends AbstractUnitTestCase
{
    /**
     * The opcodes of the docblock parser (phalcon/annotations). Reading
     * attributes must work when that package is not installed.
     */
    private const OPCODE = 'Phalcon\Annotations\Docblock\Scanner\Opcode';

    public function setUp(): void
    {
        $includeFile = Talon::settings()
                            ->supportPath('assets/Annotations/TestClassAttributes.php')
        ;

        require_once $includeFile;
    }

    /**
     * The test runs in a separate process, so that no other test has loaded
     * the docblock parser before.
     *
     * @issue  https://github.com/phalcon/phalcon/issues/938
     * @author Phalcon Team <team@phalcon.io>
     * @since  2026-12-21
     */
    #[RunInSeparateProcess]
    public function testReadingAttributesDoesNotLoadTheDocblockParser(): void
    {
        $adapter = new Memory();
        $adapter->setReader(new AttributesReader());

        $reflection = $adapter->get('TestClassAttributes');
        $classes    = $reflection->getClassAnnotations();
        $properties = $reflection->getPropertiesAnnotations();

        $this->assertNotNull($classes);
        $this->assertSame(
            '/test',
            $classes->get('RoutePrefix')->getArgument(0)
        );
        $this->assertSame(
            'varchar',
            $properties['name']->get('Column')->getNamedArgument('type')
        );
        $this->assertFalse(enum_exists(self::OPCODE, false));
    }
}
