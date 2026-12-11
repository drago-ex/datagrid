<?php declare(strict_types=1);

namespace Drago\Datagrid\Filter;

use Closure;
use Drago\Datagrid\Column\Column;
use Drago\Datagrid\Options;
use Drago\Permission\View;
use Nette\Application\UI\Control;
use Nette\Application\UI\Form;
use Nette\Application\UI\Presenter;
use Nette\Localization\Translator;
use Nette\Utils\Html;
use stdClass;
use function array_key_exists, is_int, is_string;


/**
 * DataGrid filter component; its signals and form only change what the grid shows.
 *
 * @property-read FilterTextTemplate $template
 */
#[View]
final class FilterTextControl extends Control
{
	/** @var Closure(array<string, mixed>): void|null */
	private ?Closure $onFilterChanged = null;

	/** @var Closure(): void|null */
	private ?Closure $onReset = null;

	/** @var Closure(string): void|null */
	private ?Closure $onClearFilter = null;

	private string $filterMode = Options::FilterModeTop;

	/** @var array<string, Column> */
	private array $columns = [];

	/** @var array<string, mixed> */
	private array $values = [];

	private bool $hasActiveFilters = false;
	private ?Translator $translator = null;


	public function setTranslator(?Translator $translator): void
	{
		$this->translator = $translator;
	}


	/** @param callable(array<string, mixed>): void $callback */
	public function onFilterChanged(callable $callback): void
	{
		$this->onFilterChanged = $callback(...);
	}


	public function setFilterMode(string $mode): void
	{
		$this->filterMode = $mode;
	}


	public function getFormId(): string
	{
		$path = $this->lookupPath(Presenter::class);
		return 'dg-filter-' . str_replace(['-', ':'], '_', $path);
	}


	/** @param callable(): void $callback */
	public function onReset(callable $callback): void
	{
		$this->onReset = $callback(...);
	}


	/** @param callable(string): void $callback */
	public function onClearFilter(callable $callback): void
	{
		$this->onClearFilter = $callback(...);
	}


	public function handleResetFilters(): void
	{
		$this->values = [];
		$this->hasActiveFilters = false;

		if ($this->onReset) {
			($this->onReset)();
		}
	}


	public function handleClearFilter(string $name): void
	{
		if (!isset($this->columns[$name]) || $this->columns[$name]->filter === null) {
			return;
		}

		unset($this->values[$name]);
		$this->setValues($this->values);

		if ($this->onClearFilter) {
			($this->onClearFilter)($name);
		}
	}


	/** @param array<string, Column> $columns */
	public function setColumns(array $columns): void
	{
		$this->columns = $columns;
	}


	/** @param array<string, mixed> $values */
	public function setValues(array $values): void
	{
		$this->values = $values;
		$this->hasActiveFilters = false;

		foreach ($values as $value) {
			if ($value !== null && $value !== '') {
				$this->hasActiveFilters = true;
				break;
			}
		}
	}


	public function render(): void
	{
		$template = $this->template;
		if ($this->translator !== null) {
			$template->setTranslator($this->translator);
		}

		if ($this->filterMode === Options::FilterModeInline) {
			$this['form']->getElementPrototype()->id = $this->getFormId();
		}

		$templateFile = $this->filterMode === Options::FilterModeInline
			? __DIR__ . '/filter-inline.latte'
			: __DIR__ . '/filter.latte';
		$this->template->setFile($templateFile);
		$this->template->hasActiveFilters = $this->hasActiveFilters;
		$this->template->filterValues = $this->values;
		$this->template->render();
	}


	protected function createComponentForm(): Form
	{
		$form = new Form;
		$form->setMethod($form::Get);
		$form->setTranslator($this->translator);

		foreach ($this->columns as $column) {
			if ($column->filter !== null) {
				$type = $column->filter->getInputType();
				$name = $column->name;

				if ($type === 'text') {
					$form->addText($name, $column->label)
						->setHtmlAttribute('class', 'form-control form-control-sm datagrid-control')
						->setHtmlAttribute('data-items-filter')
						->setHtmlAttribute('placeholder', 'Search...')
						->setHtmlAttribute('autocomplete', 'off')
						->setDefaultValue($this->values[$name] ?? '');

				} elseif ($type === 'select') {
					$filter = $column->filter instanceof SelectFilter ? $column->filter : new SelectFilter([]);
					$items = $filter->items;
					$options = [];
					foreach ($items as $value => $label) {
						$attributes = $filter->getOptionAttributes($value);
						$options[$value] = !$filter->translate || $attributes !== []
							// an Html option is not translated by the form: a label with attributes is translated here
							? Html::el($attributes !== [] ? 'option' : null, $attributes)
								->setText($filter->translate && $this->translator !== null ? $this->translator->translate($label) : $label)
							: $label;
					}

					$select = $form->addSelect($name, $column->label, $options)
						->setHtmlAttribute('class', trim('form-select form-select-sm datagrid-control ' . $filter->getClass()))
						->setHtmlAttribute('data-items-filter')
						->setPrompt('All')
						->setDefaultValue($this->getSelectDefaultValue($name, $items));
					foreach ($filter->getAttributes() as $attribute => $attributeValue) {
						$select->setHtmlAttribute($attribute, $attributeValue);
					}

				} elseif ($type === 'date') {
					// the calendar of the datepicker (compostrap); a range is chosen in two months side by side
					$range = $column->filter instanceof DateFilter && $column->filter->range;
					$input = $form->addText($name, $column->label)
						->setHtmlAttribute(
							'class',
							'form-control form-control-sm datagrid-control' . ($range ? ' datagrid-control-range' : ''),
						)
						->setHtmlAttribute('data-items-filter')
						->setHtmlAttribute('data-bs-toggle', 'datepicker')
						->setHtmlAttribute('autocomplete', 'off')
						->setDefaultValue($this->values[$name] ?? '');
					if ($range) {
						$input->setHtmlAttribute('data-bs-selection-mode', 'multiple-ranged')
							->setHtmlAttribute('data-bs-display-months-count', 2);
					}
				}
			}
		}

		$form->onSuccess[] = function (Form $form, stdClass $values): void {
			/** @var array<string, mixed> $valuesArray */
			$valuesArray = (array) $values;

			// Trim all string values
			$valuesArray = array_map(fn($v) => is_string($v) ? trim($v) : $v, $valuesArray);

			// Remove empty values to keep persistent parameters and URL clean
			$valuesArray = array_filter($valuesArray, fn($v) => $v !== null && $v !== '');

			$this->setValues($valuesArray);

			if ($this->onFilterChanged) {
				($this->onFilterChanged)($valuesArray);
			}
		};

		return $form;
	}


	/** @param array<int|string, string> $items */
	private function getSelectDefaultValue(string $name, array $items): int|string|null
	{
		$value = $this->values[$name] ?? null;

		if ($value === null || $value === '') {
			return null;
		}

		if ((is_int($value) || is_string($value)) && array_key_exists($value, $items)) {
			return $value;
		}

		return null;
	}
}
