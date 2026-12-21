<?php declare(strict_types=1);

/**
 * Test: DataGrid row actions
 */

use Dibi\Connection;
use Drago\Datagrid\Action;
use Drago\Datagrid\DataGrid;
use Drago\Datagrid\Exception\InvalidConfigurationException;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


function createGrid(): DataGrid
{
	return (new DataGrid)
		->setDataSource((new Connection(['driver' => 'dummy']))->select('*')->from('items'))
		->setPrimaryKey('id');
}


test('The edit and delete shortcuts add menu items with default labels, the delete one red', function () {
	$grid = createGrid();
	$edit = $grid->addActionEdit(fn(int $id) => null);
	$delete = $grid->addActionDelete(fn(int $id) => null, 'Remove');

	Assert::same(['edit', 'Edit', null, false], [$edit->name, $edit->label, $edit->class, $edit->danger]);
	Assert::same(['delete', 'Remove', null, true], [$delete->name, $delete->label, $delete->class, $delete->danger]);
});


test('The shortcuts have icons, other actions only when given one', function () {
	$grid = createGrid();
	Assert::same('bi bi-pencil', $grid->addActionEdit(fn(int $id) => null)->icon);
	Assert::same('bi bi-trash', $grid->addActionDelete(fn(int $id) => null)->icon);
	Assert::null($grid->addAction('archive', 'Archive', fn(int $id) => null)->icon);
	Assert::same('bi bi-check', $grid->addAction('approve', 'Approve', fn(int $id) => null, icon: 'bi bi-check')->icon);
});


test('An action calls its callback with the row ID', function () {
	$ids = [];
	$action = new Action('approve', 'Approve', function (int $id) use (&$ids): void {
		$ids[] = $id;
	});
	$action->execute(5);

	Assert::same([5], $ids);
});


test('The condition decides whether the row shows the action', function () {
	$action = createGrid()->addAction(
		'approve',
		'Approve',
		fn(int $id) => null,
		condition: fn(array $row): bool => $row['approved'] === 0,
	);

	Assert::true($action->isVisible(['approved' => 0]));
	Assert::false($action->isVisible(['approved' => 1]));
});


test('A hidden action is not shown in any row, whatever its condition says', function () {
	$action = createGrid()->addAction(
		'approve',
		'Approve',
		fn(int $id) => null,
		condition: fn(array $row): bool => true,
	)->setVisible(false);

	Assert::false($action->isVisible());
	Assert::false($action->isVisible(['approved' => 0]));
	Assert::true($action->setVisible()->isVisible(['approved' => 0]));
});


test('Without a row only the visibility decides, the condition is not asked', function () {
	$action = createGrid()->addAction(
		'approve',
		'Approve',
		fn(int $id) => null,
		condition: fn(array $row): bool => throw new LogicException('Must not be called.'),
	);

	Assert::true($action->isVisible());
});


test('The action name is not a signal, so the old "edit!" is refused', function () {
	Assert::exception(
		fn() => createGrid()->addAction('edit!', 'Edit', fn(int $id) => null),
		InvalidConfigurationException::class,
		"Action name 'edit!' may contain only letters, digits, '-' and '_'.",
	);
});


test('An action name can be used only once', function () {
	$grid = createGrid();
	$grid->addActionEdit(fn(int $id) => null);

	Assert::exception(
		fn() => $grid->addAction('edit', 'Edit', fn(int $id) => null),
		InvalidConfigurationException::class,
		"Action 'edit' already exists.",
	);
});


test('The row click must name an added action', function () {
	$grid = createGrid()->setRowClickAction('edit');

	Assert::exception(
		fn() => $grid->render(),
		InvalidConfigurationException::class,
		"Row click action 'edit' is not added by addAction().",
	);
});


test('An unknown action from the URL is ignored', function () {
	$grid = createGrid();
	$grid->addActionEdit(fn(int $id) => throw new LogicException('Must not be called.'));

	Assert::noError(fn() => $grid->handleAction('drop', 1));
});


test('A signal of a hidden action, or of a row its condition leaves out, does not run the callback', function () {
	$called = [];
	$grid = createGrid();
	$grid->addAction('approve', 'Approve', function (int $id) use (&$called): void {
		$called[] = "approve $id";
	});
	$grid->addAction('delete', 'Delete', function (int $id) use (&$called): void {
		$called[] = "delete $id";
	})->setVisible(false);
	$grid->addAction('publish', 'Publish', function (int $id) use (&$called): void {
		$called[] = "publish $id";
	}, condition: fn(array $row): bool => true);

	$grid->handleAction('approve', 3);
	$grid->handleAction('delete', 3);
	// the dummy data source has no row 3, so the condition cannot accept it
	$grid->handleAction('publish', 3);

	Assert::same(['approve 3'], $called);
});


test('A row link replaces the row click action and the other way round', function () {
	$grid = createGrid()->setRowClickAction('edit');
	$grid->setRowClickLink(fn(array $row): ?string => null);

	// the action 'edit' is not added, but the link replaced it, so rendering gets past the check of the row click
	$e = Assert::exception(fn() => $grid->render(), Throwable::class);
	Assert::notSame("Row click action 'edit' is not added by addAction().", $e->getMessage());

	$grid->setRowClickAction('edit');
	Assert::exception(
		fn() => $grid->render(),
		InvalidConfigurationException::class,
		"Row click action 'edit' is not added by addAction().",
	);
});
