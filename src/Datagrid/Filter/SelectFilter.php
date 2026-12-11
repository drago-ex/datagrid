<?php declare(strict_types=1);

namespace Drago\Datagrid\Filter;

use Dibi\Fluent;
use function array_key_exists, is_scalar;


/** Select/dropdown DataGrid filter. */
class SelectFilter implements Filter
{
	public function __construct(
		/** @var array<int|string, string> Dropdown options */
		public array $items,
		/** Whether the option labels are translated; data (e.g. names from the database) are not. */
		public bool $translate = true,
		/**
		 * @var array<string, scalar|null> HTML attributes of the select, e.g. a class or a data attribute of a script
		 * that enhances it; a class is added to the classes of the grid
		 */
		public array $attributes = [],
		/** @var array<int|string, array<string, scalar|null>> HTML attributes of the options by their values */
		public array $optionAttributes = [],
	) {
	}


	/**
	 * Returns the HTML attributes of the select without its class.
	 * @return array<string, scalar|null>
	 */
	public function getAttributes(): array
	{
		$attributes = $this->attributes;
		unset($attributes['class']);
		return $attributes;
	}


	/** Returns the class added to the classes of the grid, null for none. */
	public function getClass(): ?string
	{
		$class = $this->attributes['class'] ?? null;
		return $class !== null && $class !== '' ? (string) $class : null;
	}


	/**
	 * Returns the HTML attributes of the option of the value.
	 * @return array<string, scalar|null>
	 */
	public function getOptionAttributes(int|string $value): array
	{
		return $this->optionAttributes[$value] ?? [];
	}


	/** Applies exact-match filter condition. Only configured options are accepted, because values come from the URL. */
	public function apply(Fluent $fluent, string $column, mixed $value): void
	{
		if (!is_scalar($value) || $value === '' || !array_key_exists((string) $value, $this->items)) {
			return;
		}

		$fluent->where('%n = %s', $column, $value);
	}


	/** Returns input type identifier. */
	public function getInputType(): string
	{
		return 'select';
	}
}
