<?php declare(strict_types=1);

namespace Drago\Datagrid;

use Closure;
use Dibi\Fluent;
use Dibi\Row;
use Drago\Datagrid\Column\Column;
use Drago\Datagrid\Column\ColumnDate;
use Drago\Datagrid\Column\ColumnText;
use Drago\Datagrid\Exception\InvalidColumnException;
use Drago\Datagrid\Exception\InvalidConfigurationException;
use Drago\Datagrid\Exception\InvalidDataSourceException;
use Drago\Datagrid\Filter\FilterTextControl;
use Drago\Datagrid\PageSize\PageSizeControl;
use Drago\Datagrid\Paginator\PaginatorControl;
use Drago\Permission\Privilege;
use Drago\Permission\View;
use Nette\Application\AbortException;
use Nette\Application\Attributes\Persistent;
use Nette\Application\Attributes\Requires;
use Nette\Application\Responses\CallbackResponse;
use Nette\Application\UI\Control;
use Nette\Application\UI\InvalidLinkException;
use Nette\Http\IRequest;
use Nette\Http\IResponse;
use Nette\Localization\Translator;
use Nette\Utils\Paginator as UtilsPaginator;
use function array_key_exists, count, is_array, is_scalar, sprintf;


/**
 * DataGrid component for displaying tabular data
 * with filtering, sorting, pagination, row actions, bulk actions and a CSV export.
 * @property-read DataGridTemplate $template
 */
class DataGrid extends Control
{
	#[Persistent]
	public ?string $column = null;

	#[Persistent]
	public string $order = Options::OrderAsc;

	#[Persistent]
	public int $page = Options::DefaultPage;

	#[Persistent]
	public int $itemsPerPage = Options::DefaultItemsPerPage;

	/** @var array<string, mixed> Persistent current filter values */
	#[Persistent]
	public array $filterValues = [];

	private bool $autoHideActions = false;
	private ?string $rowClickAction = null;

	/** @var (Closure(array<string, mixed>): ?string)|null */
	private ?Closure $rowClickLink = null;
	private ?Fluent $source = null;
	private ?string $primaryKey = null;

	/** @var array<string, Column> */
	private array $columns = [];

	/** @var array<string, Action> */
	private array $actions = [];

	/** @var array<string, BulkAction> */
	private array $bulkActions = [];

	private string $exportFile = 'export.csv';
	private string $exportDelimiter = ';';
	private bool $exportButton = false;

	private string $filterMode = Options::FilterModeTop;
	private UtilsPaginator $paginator;
	private int $totalItems = 0;
	private ?Translator $translator = null;
	private ?string $historyUrl = null;


	public function __construct()
	{
		$this->paginator = new UtilsPaginator;
	}


	public function setAutoHideActions(bool $autoHide = true): self
	{
		$this->autoHideActions = $autoHide;
		return $this;
	}


	/**
	 * A click on the row runs the row action with this name (its item is then not in the menu of the row),
	 * or with Options::RowClickSelect ('select') it chooses the row for the bulk actions like its checkbox.
	 */
	public function setRowClickAction(string $name): self
	{
		$this->rowClickAction = $name;
		$this->rowClickLink = null;
		return $this;
	}


	/**
	 * A click on the row opens the link the callback gives for it, typically a signal of the control that only shows
	 * the row (a detail in an offcanvas); unlike a row action it needs no privilege named like an action, the signal
	 * checks its own. A row with null is not clickable. It replaces setRowClickAction() and the other way round.
	 * @param callable(array<string, mixed>): ?string $link Receives the row
	 */
	public function setRowClickLink(callable $link): self
	{
		$this->rowClickLink = $link(...);
		$this->rowClickAction = null;
		return $this;
	}


	public function setTranslator(?Translator $translator): self
	{
		$this->translator = $translator;
		return $this;
	}


	public function getTranslator(): ?Translator
	{
		return $this->translator;
	}


	/** Sets the filter display mode ('top' or 'inline'). */
	public function setFilterMode(string $mode): self
	{
		$this->filterMode = $mode;
		return $this;
	}


	public function setDataSource(Fluent $source): self
	{
		$this->source = $source;
		return $this;
	}


	public function setPrimaryKey(string $primaryKey): self
	{
		$this->primaryKey = $primaryKey;
		return $this;
	}


	/**
	 * Adds a text column to the DataGrid.
	 * @throws InvalidColumnException
	 */
	public function addColumnText(
		string $name,
		string $label,
		bool $sortable = true,
		?Closure $formatter = null,
	): ColumnText
	{
		$column = new ColumnText($name, $label, $sortable, $formatter);
		$this->addColumn($column);
		return $column;
	}


	/**
	 * Adds a date column to the DataGrid.
	 * @throws InvalidColumnException
	 */
	public function addColumnDate(
		string $name,
		string $label,
		bool $sortable = true,
		string $format = Options::DateFormat,
		?Closure $formatter = null,
	): ColumnDate
	{
		$column = new ColumnDate($name, $label, $sortable, $format, $formatter);
		$this->addColumn($column);
		return $column;
	}


	/**
	 * Adds a row action; actions are rendered in the order they are added.
	 * The grid is not redrawn after the action, the callback calls redrawDataGrid() when it changes data.
	 * @param callable(int): void $callback Receives the row ID
	 * @param callable(array<string, mixed>): bool|null $condition Decides whether the row shows the action
	 * @throws InvalidConfigurationException
	 */
	public function addAction(
		string $name,
		string $label,
		callable $callback,
		?string $class = null,
		?callable $condition = null,
		?string $icon = null,
		bool $danger = false,
	): Action
	{
		if (!preg_match('#^[a-zA-Z0-9_-]+$#D', $name)) {
			throw new InvalidConfigurationException("Action name '$name' may contain only letters, digits, '-' and '_'.");
		}
		if ($name === Options::RowClickSelect) {
			throw new InvalidConfigurationException("Action name '$name' is reserved for setRowClickAction().");
		}
		if (isset($this->actions[$name])) {
			throw new InvalidConfigurationException("Action '$name' already exists.");
		}

		$action = new Action($name, $label, $callback, $class, $icon, $danger);
		if ($condition !== null) {
			$action->setCondition($condition);
		}
		return $this->actions[$name] = $action;
	}


	/**
	 * Adds the 'edit' action with a pencil.
	 * @param callable(int): void $callback Receives the row ID
	 * @throws InvalidConfigurationException
	 */
	public function addActionEdit(callable $callback, string $label = 'Edit'): Action
	{
		return $this->addAction('edit', $label, $callback, icon: 'bi bi-pencil');
	}


	/**
	 * Adds the 'delete' action, red and separated from the other actions.
	 * @param callable(int): void $callback Receives the row ID
	 * @throws InvalidConfigurationException
	 */
	public function addActionDelete(callable $callback, string $label = 'Delete'): Action
	{
		return $this->addAction('delete', $label, $callback, icon: 'bi bi-trash', danger: true);
	}


	/**
	 * Adds an action for the rows chosen by their checkboxes; the grid then has the column of checkboxes and
	 * the bar with the buttons of these actions, in the order they are added.
	 * The grid is not redrawn after the action, the callback calls redrawDataGrid() when it changes data.
	 * @param callable(list<int>): void $callback Receives the IDs of the chosen rows
	 * @param bool $single The action is for one row only, its button is disabled while more rows are chosen
	 * @param bool $ajax false for an action that answers with a file
	 * @throws InvalidConfigurationException
	 */
	public function addBulkAction(
		string $name,
		string $label,
		callable $callback,
		?string $icon = null,
		bool $danger = false,
		bool $single = false,
		bool $ajax = true,
	): BulkAction
	{
		if (!preg_match('#^[a-zA-Z0-9_-]+$#D', $name)) {
			throw new InvalidConfigurationException("Bulk action name '$name' may contain only letters, digits, '-' and '_'.");
		}
		if (isset($this->bulkActions[$name])) {
			throw new InvalidConfigurationException("Bulk action '$name' already exists.");
		}

		return $this->bulkActions[$name] = new BulkAction($name, $label, $callback, $icon, $danger, $single, $ajax);
	}


	/**
	 * Adds the bulk action 'edit' for one chosen row.
	 * @param callable(int): void $callback Receives the row ID
	 * @throws InvalidConfigurationException
	 */
	public function addBulkActionEdit(callable $callback, string $label = 'Edit'): BulkAction
	{
		return $this->addBulkAction('edit', $label, fn(array $ids) => $callback($ids[0]), 'bi bi-pencil', single: true);
	}


	/**
	 * Adds the bulk action 'delete' with a red button.
	 * @param callable(list<int>): void $callback Receives the IDs of the chosen rows
	 * @throws InvalidConfigurationException
	 */
	public function addBulkActionDelete(callable $callback, string $label = 'Delete'): BulkAction
	{
		return $this->addBulkAction('delete', $label, $callback, 'bi bi-trash', danger: true);
	}


	/**
	 * Adds the bulk action 'export': the chosen rows as a CSV file (its name and delimiter come from setExport()).
	 * @throws InvalidConfigurationException
	 */
	public function addBulkActionExport(string $label = 'Export'): BulkAction
	{
		return $this->addBulkAction('export', $label, fn(array $ids) => $this->sendExport($ids), 'bi bi-download', ajax: false);
	}


	/**
	 * Sets the CSV export: the name of the file and the delimiter (a semicolon opens in a spreadsheet with
	 * a decimal comma, e.g. the Czech one). With the button, the grid shows "Export" under the table, which
	 * exports all rows of the current filters, not only the shown page.
	 */
	public function setExport(string $fileName = 'export.csv', string $delimiter = ';', bool $button = true): self
	{
		$this->exportFile = $fileName;
		$this->exportDelimiter = $delimiter;
		$this->exportButton = $button;
		return $this;
	}


	/**
	 * Sorts by the column; the current page, filters and page size stay in the persistent parameters.
	 * @throws InvalidLinkException
	 */
	#[View]
	public function handleSort(string $column, string $sortOrder = Options::OrderAsc): void
	{
		if (!isset($this->columns[$column]) || !$this->columns[$column]->sortable) {
			return;
		}
		if (!in_array($sortOrder, [Options::OrderAsc, Options::OrderDesc], true)) {
			return;
		}

		$this->column = $column;
		$this->order = $sortOrder;

		$this->redrawDataGrid();
	}


	/**
	 * Executes a row action; the grid state (filters, page, sorting) comes from the persistent
	 * parameters, which every link of the grid carries. drago-ex/permission checks it as the privilege
	 * named like the action ("edit", "delete").
	 */
	#[Privilege(parameter: 'name')]
	public function handleAction(string $name, int $id): void
	{
		$action = $this->actions[$name] ?? null;
		if ($action === null || $id <= 0) {
			return;
		}

		// a hidden action (setVisible) or one its row condition leaves out has no button, so it is not run
		// by a signal sent directly either; the row is loaded only for an action with a condition
		if (!$action->isVisible()) {
			return;
		}

		if ($action->hasCondition()) {
			$row = $this->findRow($id);
			if ($row === null || !$action->isVisible($row)) {
				return;
			}
		}

		// Opening a form or a dialog changes nothing in the grid, so the callback calls
		// redrawDataGrid() itself when the action changes the data.
		$action->execute($id);
	}


	/**
	 * Executes a bulk action for the rows whose checkboxes came in the POST field "ids". drago-ex/permission
	 * checks it as the privilege named like the action ("delete", "export").
	 */
	#[Privilege(parameter: 'name')]
	#[Requires(methods: 'POST')]
	public function handleBulk(string $name): void
	{
		$action = $this->bulkActions[$name] ?? null;
		if ($action === null || !$action->isVisible()) {
			return;
		}

		$ids = $this->getSelectedIds();
		if ($ids === [] || ($action->single && count($ids) !== 1)) {
			return;
		}

		$action->execute($ids);
	}


	/**
	 * Changes the state of a row by the menu of its badge (ColumnText::setState()); the chosen value comes in
	 * the POST field "value". drago-ex/permission checks it as the privilege named like the state ("publish").
	 */
	#[Privilege(parameter: 'name')]
	#[Requires(methods: 'POST')]
	public function handleState(string $name, int $id): void
	{
		$post = $this->getPresenter()->getHttpRequest()->getPost('value');
		if ($id <= 0 || !is_scalar($post)) {
			return;
		}

		foreach ($this->columns as $column) {
			if ($column instanceof ColumnText && $column->getStateName() === $name && $column->isStateEnabled()) {
				$column->changeState($id, (string) $post);
				return;
			}
		}
	}


	/**
	 * Sends all rows of the current filters as a CSV file (the button of setExport()).
	 * @throws AbortException
	 */
	#[Privilege('export')]
	public function handleExport(): void
	{
		if ($this->exportButton) {
			$this->sendExport();
		}
	}


	/**
	 * Persistent parameters come from the URL, so values the grid does not offer are replaced
	 * with defaults: an unbounded page size could load the whole table.
	 * @param array<string, mixed> $params
	 */
	public function loadState(array $params): void
	{
		parent::loadState($params);

		if (!in_array($this->itemsPerPage, Options::PageSizes, true)) {
			$this->itemsPerPage = Options::DefaultItemsPerPage;
		}
		if ($this->page < 1) {
			$this->page = Options::DefaultPage;
		}
		if (!in_array($this->order, [Options::OrderAsc, Options::OrderDesc], true)) {
			$this->order = Options::OrderAsc;
		}

		$this->filterValues = array_filter($this->filterValues, is_scalar(...));
	}


	/**
	 * Returns current filter values.
	 * @return array<string, mixed>
	 */
	public function getFilterValues(): array
	{
		return $this->filterValues;
	}


	/**
	 * Renders the DataGrid with current filters, sorting, and pagination.
	 * @throws InvalidColumnException
	 * @throws InvalidConfigurationException
	 * @throws InvalidDataSourceException
	 */
	public function render(): void
	{
		$data = clone $this->validateConfiguration();

		$this['filters']->setValues($this->filterValues);

		$this->applyFilters($data);
		$this->applySorting($data);
		$this->calculateTotalItems($data);

		$pageRows = $this->fetchPageRows($data);
		$this->validatePrimaryKeyExists($pageRows);
		$this->validateColumns($pageRows);
		$this->renderTemplate($pageRows);
	}


	/**
	 * Redraws the DataGrid component and its subcomponents in AJAX requests
	 * while preserving filters, sorting, and pagination.
	 * @throws InvalidLinkException
	 */
	public function redrawDataGrid(): void
	{
		if (!$this->getPresenter()->isAjax()) {
			return;
		}

		if ($this->historyUrl !== null) {
			$this->getPresenter()->payload->postGet = true;
			$this->getPresenter()->payload->url = $this->historyUrl;
			$this->historyUrl = null;
		} else {
			$this->getPresenter()->payload->url = $this->getPresenter()->link('//this');
		}

		$this->redrawControl('dataGrid');

		foreach ([$this['paginator'], $this['filters'], $this['pageSize']] as $component) {
			$component->redrawControl();
		}
	}


	protected function createComponentFilters(): FilterTextControl
	{
		$filter = new FilterTextControl;
		$filter->setTranslator($this->translator);
		$filter->setColumns($this->columns);
		$filter->setValues($this->filterValues);
		$filter->setFilterMode($this->filterMode);
		$filter->onFilterChanged(function (array $values): void {
			$this->filterValues = $values;
			$this->page = 1;
			$this->redrawDataGrid();
		});

		$filter->onReset(function (): void {
			$this->filterValues = [];
			$this->page = 1;
			$this->historyUrl = $this->link('//this', ['filterValues' => []]);
			$this->redrawDataGrid();
		});

		$filter->onClearFilter(function (string $name): void {
			unset($this->filterValues[$name]);
			$this->page = 1;
			$this->historyUrl = $this->link('//this', ['filterValues' => $this->filterValues]);
			$this->redrawDataGrid();
		});

		return $filter;
	}


	protected function createComponentPaginator(): PaginatorControl
	{
		$control = new PaginatorControl;
		$control->setTranslator($this->translator);
		$control->onPageChanged(function (int $page): void {
			$this->page = $page;
			$this->redrawDataGrid();
		});

		if ($this->paginator->getItemCount() > 0) {
			$control->setPaginator($this->paginator->getPage(), $this->paginator->getItemsPerPage(), $this->paginator->getItemCount());
		}

		return $control;
	}


	protected function createComponentPageSize(): PageSizeControl
	{
		$control = new PageSizeControl;
		$control->setTranslator($this->translator);
		$control->setTotalItems($this->totalItems);
		$control->setCurrentPageSize($this->itemsPerPage);

		$control->onPageChanged(function (int $page, int $itemsPerPage): void {
			$this->page = $page;
			$this->itemsPerPage = $itemsPerPage;
			$this->redrawDataGrid();
		});

		return $control;
	}


	/**
	 * The IDs of the chosen rows from the POST field "ids": positive whole numbers, each once.
	 * @return list<int>
	 */
	private function getSelectedIds(): array
	{
		$values = $this->getPresenter()->getHttpRequest()->getPost('ids');
		if (!is_array($values)) {
			return [];
		}

		$ids = [];
		foreach ($values as $value) {
			if (is_scalar($value) && ctype_digit((string) $value) && (int) $value > 0) {
				$ids[(int) $value] = (int) $value;
			}
		}

		return array_values($ids);
	}


	/**
	 * Sends the rows of the current filters and sorting as a CSV file; with IDs only those rows.
	 * @param list<int>|null $ids
	 * @throws AbortException
	 */
	private function sendExport(?array $ids = null): void
	{
		if ($this->source === null) {
			return;
		}

		$data = clone $this->source;
		$this->applyFilters($data);
		$this->applySorting($data);
		if ($ids !== null && $this->primaryKey !== null) {
			$data->where('%n IN %in', $this->primaryKey, $ids);
		}

		foreach ($this->columns as $column) {
			$column->setTranslator($this->translator);
		}

		$csv = (new CsvExport($this->columns, $this->exportDelimiter, $this->translator))->write($data->fetchAll());
		$fileName = $this->exportFile;

		$this->getPresenter()->sendResponse(new CallbackResponse(
			function (IRequest $request, IResponse $response) use ($csv, $fileName): void {
				$response->setContentType('text/csv', 'utf-8');
				$response->setHeader('Content-Disposition', 'attachment; filename="' . addcslashes($fileName, '"\\') . '"');
				echo $csv;
			},
		));
	}


	/**
	 * The row of the ID from the data source, for the condition of an action; null when it does not exist.
	 * @return array<string, mixed>|null
	 */
	private function findRow(int $id): ?array
	{
		if ($this->source === null || $this->primaryKey === null) {
			return null;
		}

		$row = (clone $this->source)
			->where('%n = ?', $this->primaryKey, $id)
			->fetch();

		return $row === null ? null : (array) $row;
	}


	/**
	 * Adds a column internally and validates uniqueness.
	 * @throws InvalidColumnException
	 */
	private function addColumn(Column $column): void
	{
		if (isset($this->columns[$column->name])) {
			throw new InvalidColumnException("Column '{$column->name}' already exists.");
		}
		$this->columns[$column->name] = $column;
	}


	/**
	 * Validates configuration before rendering and returns the data source.
	 * @throws InvalidConfigurationException
	 * @throws InvalidDataSourceException
	 */
	private function validateConfiguration(): Fluent
	{
		if ($this->source === null) {
			throw new InvalidDataSourceException('Data source is not set.');
		}
		if (($this->actions !== [] || $this->bulkActions !== []) && $this->primaryKey === null) {
			throw new InvalidConfigurationException('Primary key must be set when using actions.');
		}
		foreach ($this->columns as $column) {
			if ($column instanceof ColumnText && $column->getStateName() !== null && $this->primaryKey === null) {
				throw new InvalidConfigurationException('Primary key must be set when using a state menu.');
			}
		}
		if ($this->rowClickAction === Options::RowClickSelect) {
			if ($this->bulkActions === []) {
				throw new InvalidConfigurationException('The row click chooses rows for bulk actions, add one by addBulkAction().');
			}
		} elseif ($this->rowClickAction !== null && !isset($this->actions[$this->rowClickAction])) {
			throw new InvalidConfigurationException("Row click action '{$this->rowClickAction}' is not added by addAction().");
		}

		return $this->source;
	}


	/**
	 * Validates that primary key exists in fetched rows.
	 * @param list<array<string, mixed>|Row> $pageRows
	 * @throws InvalidColumnException
	 */
	private function validatePrimaryKeyExists(array $pageRows): void
	{
		if ($this->primaryKey === null || $pageRows === []) {
			return;
		}

		$firstRow = (array) $pageRows[0];
		if (!array_key_exists($this->primaryKey, $firstRow)) {
			throw new InvalidColumnException(
				sprintf(
					'Primary key "%s" not found in data source. Ensure the column is selected in your query and the name is correct.',
					$this->primaryKey,
				),
			);
		}
	}


	private function applyFilters(Fluent $data): void
	{
		if (empty($this->filterValues)) {
			return;
		}
		foreach ($this->columns as $colName => $col) {
			if ($col->filter !== null && isset($this->filterValues[$colName])) {
				$col->filter->apply($data, $colName, $this->filterValues[$colName]);
			}
		}
	}


	private function applySorting(Fluent $data): void
	{
		if ($this->column === null || !isset($this->columns[$this->column])) {
			return;
		}
		$columnObj = $this->columns[$this->column];
		$order = in_array($this->order, [Options::OrderAsc, Options::OrderDesc], true)
			? $this->order
			: Options::OrderAsc;

		$data->removeClause('ORDER BY');
		$columnObj->applySorting($data, $order);
	}


	private function calculateTotalItems(Fluent $data): void
	{
		$this->totalItems = $data->count();
	}


	/**
	 * Fetches current page rows based on paginator.
	 * @return list<array<string, mixed>>
	 */
	private function fetchPageRows(Fluent $data): array
	{
		$this->paginator->setItemsPerPage($this->itemsPerPage > 0 ? $this->itemsPerPage : $this->totalItems);
		$this->paginator->setPage($this->page);
		$this->paginator->setItemCount($this->totalItems);

		if ($this->itemsPerPage > 0) {
			$data->limit($this->itemsPerPage)->offset($this->paginator->getOffset());
		}

		/** @var list<array<string, mixed>> */
		return $data->fetchAll();
	}


	/**
	 * Validates that all defined columns exist in the data source.
	 * @param list<array<string, mixed>|Row> $pageRows
	 * @throws InvalidColumnException
	 */
	private function validateColumns(array $pageRows): void
	{
		if ($pageRows === []) {
			return;
		}

		$firstRow = (array) $pageRows[0];
		$dbColumns = array_keys($firstRow);

		foreach ($this->columns as $colName => $_) {
			if (!in_array($colName, $dbColumns, true)) {
				throw new InvalidColumnException("Column '$colName' does not exist in data source.");
			}
		}
	}


	/**
	 * Renders the template with all variables for the DataGrid.
	 * @param list<array<string, mixed>> $pageRows
	 */
	private function renderTemplate(array $pageRows): void
	{
		$template = $this->template;
		$template->control = $this;
		if ($this->translator !== null) {
			$template->setTranslator($this->translator);
		}
		$template->setFile(__DIR__ . '/datagrid.latte');

		$template->rows = $pageRows;
		$template->columns = $this->columns;
		$template->columnName = $this->column;
		$template->order = $this->order;

		foreach ($this->columns as $column) {
			$column->setTranslator($this->translator);

			// the menu of a state sends the choice to the state! signal with its name and the row ID
			if ($column instanceof ColumnText && $column->getStateName() !== null) {
				$name = $column->getStateName();
				$key = (string) $this->primaryKey;
				$column->setStateLink(fn(array $row): array => [
					$this->link('state!', ['name' => $name, 'id' => $row[$key]]),
					$this->getUniqueId() . '-' . $name . '-' . $row[$key],
				]);
			}
		}

		// bulk actions: the checkboxes and the bar are rendered only when the user may run at least one
		$template->bulkActions = array_values(array_filter(
			$this->bulkActions,
			fn(BulkAction $action): bool => $action->isVisible(),
		));
		$template->rowClickSelect = $this->rowClickAction === Options::RowClickSelect && $template->bulkActions !== [];
		$template->exportButton = $this->exportButton;

		// A hidden action has no button and no row click; the row click action has no button of its own.
		$rowClickAction = $this->rowClickAction !== null
			&& $this->rowClickAction !== Options::RowClickSelect
			&& $this->actions[$this->rowClickAction]->isVisible()
			? $this->rowClickAction
			: null;
		$template->actions = array_values(array_filter(
			$this->actions,
			fn(Action $action): bool => $action->name !== $this->rowClickAction && $action->isVisible(),
		));
		$template->autoHideActions = $this->autoHideActions;
		$template->rowClickAction = $rowClickAction;
		$template->rowClick = $rowClickAction !== null ? $this->actions[$rowClickAction] : null;
		$template->rowClickLink = $this->rowClickLink;
		$template->primaryKey = $this->primaryKey;
		$template->page = $this->paginator->getPage();
		$template->itemsPerPage = $this->paginator->getItemsPerPage();
		$template->totalItems = $this->totalItems;
		$template->filters = $this->filterValues;
		$hasFilters = false;
		foreach ($this->columns as $column) {
			if ($column->filter !== null) {
				$hasFilters = true;
				break;
			}
		}
		$template->hasFilters = $hasFilters;
		$template->filterMode = $this->filterMode;
		$template->filterFormId = ($hasFilters && $this->filterMode === Options::FilterModeInline)
			? $this['filters']->getFormId()
			: '';

		$this['paginator']->setPaginator(
			$this->paginator->getPage(),
			$this->paginator->getItemsPerPage(),
			$this->totalItems,
		);

		$this['pageSize']->setTotalItems($this->totalItems);
		$this['pageSize']->setCurrentPageSize($this->itemsPerPage);

		$template->render();
	}
}
