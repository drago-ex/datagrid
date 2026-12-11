<?php declare(strict_types=1);

/**
 * Test: DataGrid bulk actions, badges and the CSV export
 */

use Dibi\Connection;
use Drago\Datagrid\BulkAction;
use Drago\Datagrid\Column\ColumnDate;
use Drago\Datagrid\Column\ColumnText;
use Drago\Datagrid\CsvExport;
use Drago\Datagrid\DataGrid;
use Drago\Datagrid\Exception\InvalidConfigurationException;
use Drago\Datagrid\Options;
use Nette\Application\UI\Presenter;
use Nette\Http\Request;
use Nette\Http\Response;
use Nette\Http\UrlScript;
use Nette\Localization\Translator;
use Nette\Utils\Html;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


/**
 * A grid attached to a presenter whose request posted the given fields.
 * @param array<string, mixed> $post
 */
function bulkGrid(array $post = []): DataGrid
{
	$presenter = new class extends Presenter {
	};
	$presenter->setParent(null, 'Test');
	$presenter->injectPrimary(new Request(new UrlScript('http://example.com/'), $post, method: 'POST'), new Response);

	$grid = (new DataGrid)
		->setDataSource((new Connection(['driver' => 'dummy']))->select('*')->from('items'))
		->setPrimaryKey('id');
	$presenter->addComponent($grid, 'grid');

	return $grid;
}


final class CzechTranslator implements Translator
{
	public function translate(string|Stringable $message, mixed ...$parameters): string
	{
		return ['Title' => 'Název', 'Status' => 'Stav', 'Published' => 'Publikováno'][(string) $message] ?? (string) $message;
	}
}


test('The shortcuts add the edit, delete and export bulk actions', function () {
	$grid = bulkGrid();
	$edit = $grid->addBulkActionEdit(fn(int $id) => null);
	$delete = $grid->addBulkActionDelete(fn(array $ids) => null, 'Remove');
	$export = $grid->addBulkActionExport();

	Assert::same(
		['edit', 'Edit', 'bi bi-pencil', true, false, true],
		[$edit->name, $edit->label, $edit->icon, $edit->single, $edit->danger, $edit->ajax],
	);
	Assert::same(
		['delete', 'Remove', 'bi bi-trash', false, true, true],
		[$delete->name, $delete->label, $delete->icon, $delete->single, $delete->danger, $delete->ajax],
	);
	Assert::same(
		['export', 'Export', 'bi bi-download', false, false, false],
		[$export->name, $export->label, $export->icon, $export->single, $export->danger, $export->ajax],
	);
});


test('A bulk action calls its callback with the IDs of the chosen rows', function () {
	$called = [];
	$action = new BulkAction('publish', 'Publish', function (array $ids) use (&$called): void {
		$called[] = $ids;
	});
	$action->execute([3, 5]);

	Assert::same([[3, 5]], $called);
});


test('The signal takes the IDs from the POST field, each once, and drops what is not a positive number', function () {
	$called = [];
	$grid = bulkGrid(['ids' => ['5', '3', '5', '0', '-2', 'x', '1.5', ['7']]]);
	$grid->addBulkAction('publish', 'Publish', function (array $ids) use (&$called): void {
		$called[] = $ids;
	});
	$grid->handleBulk('publish');

	Assert::same([[5, 3]], $called);
});


test('An unknown or hidden bulk action and a signal without rows do not run the callback', function () {
	$fail = fn(array $ids) => throw new LogicException('Must not be called.');

	$grid = bulkGrid(['ids' => ['1']]);
	$grid->addBulkAction('publish', 'Publish', $fail)->setVisible(false);
	Assert::noError(fn() => $grid->handleBulk('publish'));
	Assert::noError(fn() => $grid->handleBulk('drop'));

	$empty = bulkGrid();
	$empty->addBulkAction('publish', 'Publish', $fail);
	Assert::noError(fn() => $empty->handleBulk('publish'));
});


test('An action for one row runs only with one chosen row and gets its ID', function () {
	$called = [];
	$callback = function (int $id) use (&$called): void {
		$called[] = $id;
	};

	$more = bulkGrid(['ids' => ['1', '2']]);
	$more->addBulkActionEdit($callback);
	$more->handleBulk('edit');
	Assert::same([], $called);

	$one = bulkGrid(['ids' => ['2']]);
	$one->addBulkActionEdit($callback);
	$one->handleBulk('edit');
	Assert::same([2], $called);
});


test('A bulk action has a plain name used only once and needs a primary key', function () {
	$grid = bulkGrid();
	$grid->addBulkAction('publish', 'Publish', fn(array $ids) => null);

	Assert::exception(
		fn() => $grid->addBulkAction('publish', 'Publish', fn(array $ids) => null),
		InvalidConfigurationException::class,
		"Bulk action 'publish' already exists.",
	);
	Assert::exception(
		fn() => $grid->addBulkAction('publish!', 'Publish', fn(array $ids) => null),
		InvalidConfigurationException::class,
		"Bulk action name 'publish!' may contain only letters, digits, '-' and '_'.",
	);

	$noKey = (new DataGrid)->setDataSource((new Connection(['driver' => 'dummy']))->select('*')->from('items'));
	$noKey->addBulkAction('publish', 'Publish', fn(array $ids) => null);
	Assert::exception(
		fn() => $noKey->render(),
		InvalidConfigurationException::class,
		'Primary key must be set when using actions.',
	);
});


test('The row click that chooses rows needs a bulk action and its name is not a row action', function () {
	$grid = bulkGrid()->setRowClickAction(Options::RowClickSelect);
	Assert::exception(
		fn() => $grid->render(),
		InvalidConfigurationException::class,
		'The row click chooses rows for bulk actions, add one by addBulkAction().',
	);
	Assert::exception(
		fn() => bulkGrid()->addAction('select', 'Select', fn(int $id) => null),
		InvalidConfigurationException::class,
		"Action name 'select' is reserved for setRowClickAction().",
	);
});


test('Badges show the label of a value in a light color, other values stay texts', function () {
	$column = (new ColumnText('status', 'Status', true, null))
		->setBadges(['published' => ['Published', 'success'], 1 => ['<b>On</b>', 'primary']]);

	Assert::same('<span class="badge badge-subtle theme-success">Published</span>', $column->renderCell(['status' => 'published']));
	Assert::same('<span class="badge badge-subtle theme-primary">&lt;b&gt;On&lt;/b&gt;</span>', $column->renderCell(['status' => 1]));
	Assert::same('archived', $column->renderCell(['status' => 'archived']));
	Assert::same('', $column->renderCell([]));
});


test('Badge labels are translated unless they are data', function () {
	$badges = ['published' => ['Published', 'success']];
	$translated = (new ColumnText('status', 'Status', true, null))->setBadges($badges)->setTranslator(new CzechTranslator);
	$data = (new ColumnText('status', 'Status', true, null))->setBadges($badges, translate: false)->setTranslator(new CzechTranslator);

	Assert::contains('>Publikováno<', $translated->renderCell(['status' => 'published']));
	Assert::contains('>Published<', $data->renderCell(['status' => 'published']));
});


test('The export writes the shown texts of the exportable columns, with translated labels', function () {
	$columns = [
		'title' => new ColumnText('title', 'Title', true, null),
		'status' => (new ColumnText('status', 'Status', true, null))
			->setBadges(['published' => ['Published', 'success']])
			->setTranslator(new CzechTranslator),
		'buttons' => (new ColumnText('id', 'Buttons', true, fn() => Html::el('a')->setText('Open')))->setExportable(false),
		'created' => new ColumnDate('created', 'Created', format: 'j. n. Y'),
	];

	$csv = (new CsvExport($columns, translator: new CzechTranslator))->write([
		['id' => 1, 'title' => 'Tom & "Jerry"; part 1', 'status' => 'published', 'created' => '2026-11-06 10:00:00'],
		['id' => 2, 'title' => '=SUM(A1)', 'status' => 'draft', 'created' => null],
		['id' => 3, 'title' => '-12.5', 'status' => 'draft', 'created' => null],
	]);

	Assert::same(
		"\u{FEFF}Název;Stav;Created\r\n"
		. "\"Tom & \"\"Jerry\"\"; part 1\";Publikováno;\"6. 11. 2026\"\r\n"
		. "'=SUM(A1);draft;\r\n"
		. "-12.5;draft;\r\n",
		$csv,
	);
});


test('The export leaves out what is hidden from a reader and keeps the elements of a cell apart', function () {
	$person = new ColumnText('author', 'Author', true, fn($value) => Html::el('div')
		->addHtml(Html::el('span', ['class' => 'avatar', 'aria-hidden' => 'true'])->setText('JD'))
		->addHtml(Html::el('span')->setText($value)));
	$category = new ColumnText('category', 'Category', true, fn($value) => Html::el('div')
		->addHtml(Html::el('span', ['class' => 'me-1'])->setText('Books ›'))
		->addHtml(Html::el('span')->setText($value))
		->addHtml(Html::el('i', ['class' => 'bi bi-lock-fill', 'aria-hidden' => 'true'])));
	$plain = new ColumnText('title', 'Title', true, null);

	$row = ['author' => 'John Doe', 'category' => 'Poetry & Prose', 'title' => "Tom &\n Jerry"];
	Assert::same('John Doe', $person->exportCell($row));
	Assert::same('Books › Poetry & Prose', $category->exportCell($row));
	Assert::same('Tom & Jerry', $plain->exportCell($row));
});


test('An export formatter gives the cell its data instead of the shown text, a badge too', function () {
	$formatter = fn($value) => Html::el('div')
		->addHtml(Html::el('span', ['class' => 'badge'])->setText('PDF'))
		->addHtml(Html::el('span')->setText($value));
	$file = (new ColumnText('name', 'Name', true, $formatter))
		->setExportFormatter(fn($value, array $row) => $value . ' (' . $row['file'] . ')');
	$version = (new ColumnText('versions', 'Version', true, null))
		->setBadges([0 => ['First', 'secondary']])
		->setExportFormatter(fn($value) => (int) $value + 1);
	$empty = (new ColumnText('note', 'Note', true, null))
		->setExportFormatter(fn() => null);

	$row = ['name' => 'Manual', 'file' => 'manual.pdf', 'versions' => 0, 'note' => 'x'];
	Assert::same('PDF Manual', (new ColumnText('name', 'Name', true, $formatter))->exportCell($row));
	Assert::same('Manual (manual.pdf)', $file->exportCell($row));
	Assert::same('1', $version->exportCell($row));
	Assert::same('', $empty->exportCell($row));
	Assert::true($file->hasExportFormatter());
	Assert::false((new ColumnText('name', 'Name', true, null))->hasExportFormatter());
});


test('The delimiter of the export can be changed', function () {
	$csv = (new CsvExport(['title' => new ColumnText('title', 'Title', true, null)], ','))->write([['title' => 'a,b']]);
	Assert::same("\u{FEFF}Title\r\n\"a,b\"\r\n", $csv);
});


test('A state is its badge with a menu of the states, the current one marked and without a link', function () {
	$column = (new ColumnText('status', 'Status', true, null))
		->setState('publish', fn(int $id, int|string $state) => null, [
			'published' => ['Published', 'success'],
			'draft' => ['Draft', 'secondary'],
		])
		->setStateLink(fn(array $row): array => ['/state?id=' . $row['id'], 'grid-publish-' . $row['id']]);

	Assert::same(
		'<div class="dropdown">'
		. '<button type="button" class="badge badge-subtle theme-success datagrid-state" id="grid-publish-5" data-bs-toggle="dropdown"'
		. ' data-bs-popper-config=\'{"strategy":"fixed"}\' aria-expanded="false" title="Change the state">'
		. 'Published<i class="bi bi-chevron-down" aria-hidden="true"></i></button>'
		. '<ul class="dropdown-menu">'
		. '<li><button type="button" class="dropdown-item active" aria-current="true" value="published">Published</button></li>'
		. '<li><button type="button" class="dropdown-item" data-datagrid-state="/state?id=5" value="draft">Draft</button></li>'
		. '</ul></div>',
		$column->renderCell(['id' => 5, 'status' => 'published']),
	);
	Assert::contains('theme-secondary datagrid-state', $column->renderCell(['id' => 6, 'status' => 'draft']));

	// the export writes the state only, not the items of its menu
	Assert::same('Published', $column->exportCell(['id' => 5, 'status' => 'published']));
});


test('A state of a bool column reads 1 and true, and a disabled one is a badge that is only read', function () {
	$states = [1 => ['Active', 'success'], 0 => ['Inactive', 'secondary']];
	$column = (new ColumnText('active', 'State', true, null))
		->setState('activate', fn(int $id, int|string $state) => null, $states)
		->setStateLink(fn(array $row): array => ['/state', 'x']);

	Assert::contains('theme-success datagrid-state', $column->renderCell(['active' => 1]));
	Assert::contains('theme-success datagrid-state', $column->renderCell(['active' => true]));
	Assert::contains('theme-secondary datagrid-state', $column->renderCell(['active' => false]));

	$disabled = (new ColumnText('active', 'State', true, null))
		->setState('activate', fn(int $id, int|string $state) => null, $states, enabled: false)
		->setStateLink(fn(array $row): array => ['/state', 'x']);

	Assert::same('<span class="badge badge-subtle theme-success">Active</span>', $disabled->renderCell(['active' => 1]));
	Assert::false($disabled->isStateEnabled());
});


test('The state signal calls the callback with the row ID and the posted value of a state', function () {
	$called = [];
	$callback = function (int $id, int|string $state) use (&$called): void {
		$called[] = [$id, $state];
	};
	$states = ['published' => ['Published', 'success'], 'draft' => ['Draft', 'secondary']];

	$publish = bulkGrid(['value' => 'published']);
	$publish->addColumnText('status', 'Status')->setState('publish', $callback, $states);
	$publish->handleState('publish', 4);
	$publish->handleState('other', 4);
	$publish->handleState('publish', 0);

	// the key of a number comes back as a number
	$number = bulkGrid(['value' => '0']);
	$number->addColumnText('active', 'State')
		->setState('activate', $callback, [1 => ['Active', 'success'], 0 => ['Inactive', 'secondary']]);
	$number->handleState('activate', 7);

	// a value that is not a state changes nothing
	$unknown = bulkGrid(['value' => 'deleted']);
	$unknown->addColumnText('status', 'Status')->setState('publish', $callback, $states);
	$unknown->handleState('publish', 4);

	$disabled = bulkGrid(['value' => 'published']);
	$disabled->addColumnText('status', 'Status')->setState('publish', $callback, $states, enabled: false);
	$disabled->handleState('publish', 4);

	// without the posted value nothing is changed
	$none = bulkGrid();
	$none->addColumnText('status', 'Status')->setState('publish', $callback, $states);
	$none->handleState('publish', 4);

	Assert::same([[4, 'published'], [7, 0]], $called);
});
