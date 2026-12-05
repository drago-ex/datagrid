<?php declare(strict_types=1);

/**
 * Test: DataGrid signals that change data accept only POST
 */

use Drago\Datagrid\DataGrid;
use Nette\Application\Attributes\Requires;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


/** Methods allowed by #[Requires] of the signal handler, null without the attribute. */
function methods(string $handler): ?array
{
	$attributes = (new ReflectionMethod(DataGrid::class, $handler))->getAttributes(Requires::class);
	return $attributes === [] ? null : $attributes[0]->newInstance()->methods;
}


test('A bulk action and a state change are sent only by POST (they change data)', function () {
	Assert::same(['POST'], methods('handleBulk'));
	Assert::same(['POST'], methods('handleState'));
});


test('Sorting, paging and the export only read, a link sends them', function () {
	Assert::null(methods('handleSort'));
	Assert::null(methods('handleExport'));
});
