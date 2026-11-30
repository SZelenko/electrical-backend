<?php

declare(strict_types=1);

namespace App\Tests\Unit\Panel;

use App\Panel\Violation;
use App\Panel\ViolationView;
use PHPUnit\Framework\TestCase;

final class ViolationViewTest extends TestCase
{
    public function testViolationWithParametersAndIdSuccess(): void
    {
        $view = ViolationView::toArray(new Violation('content.rails[0]', 'value.out_of_range', 'Must be between 1 and 4.', ['min' => 1, 'max' => 4], 'a0000001-1111-4111-8111-000000000001'));

        self::assertSame('content.rails[0]', $view['propertyPath']);
        self::assertSame('value.out_of_range', $view['code']);
        self::assertSame('Must be between 1 and 4.', $view['message']);
        self::assertEquals((object) ['min' => 1, 'max' => 4], $view['parameters']);
        self::assertSame('a0000001-1111-4111-8111-000000000001', $view['id'] ?? null);
    }

    public function testViolationWithoutIdHasNoIdKeySuccess(): void
    {
        $view = ViolationView::toArray(new Violation('', 'import.empty_archive', 'The archive contains no panel files.'));

        self::assertArrayNotHasKey('id', $view);
        self::assertSame(['propertyPath', 'code', 'message', 'parameters'], array_keys($view));
    }

    public function testEmptyParametersAreAnObjectInJsonError(): void
    {
        $view = ViolationView::toArray(new Violation('', 'import.invalid_archive', 'x'));

        self::assertSame('{}', json_encode($view['parameters'], JSON_THROW_ON_ERROR), 'Never `[]`.');
    }
}
