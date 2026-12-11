<?php declare(strict_types=1);

namespace Drago\Datagrid\Column;

use Closure;
use Dibi\Fluent;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Drago\Datagrid\Filter\Filter;
use Nette\Localization\Translator;
use Stringable;
use function is_scalar, sprintf;
use const ENT_HTML5, ENT_QUOTES, LIBXML_HTML_NODEFDTD, LIBXML_HTML_NOIMPLIED, LIBXML_NOERROR;


/** Base DataGrid column definition. */
abstract class Column
{
	public const string AlignLeft = 'start';
	public const string AlignCenter = 'center';
	public const string AlignRight = 'end';

	protected ?Translator $translator = null;
	private bool $naturalSort = false;
	private string $align = self::AlignLeft;
	private bool $exportable = true;

	/** @var (Closure(mixed, array<string, mixed>): mixed)|null */
	private ?Closure $exportFormatter = null;


	public function __construct(
		public readonly string $name,
		public readonly string $label,
		public readonly bool $sortable,
		public readonly ?Closure $formatter,
		public ?Filter $filter = null,
	) {
	}


	public function setFilter(Filter $filter): static
	{
		$this->filter = $filter;
		return $this;
	}


	public function setNaturalSort(bool $enable = true): static
	{
		$this->naturalSort = $enable;
		return $this;
	}


	public function isNaturalSort(): bool
	{
		return $this->naturalSort;
	}


	/**
	 * Orders the query by this column. The natural sort orders by the text before the first
	 * number, then by the number and then by the whole value, so 'Article 4' comes before
	 * 'Article 40' and values without a number keep their alphabetical place.
	 * REGEXP_SUBSTR() needs MySQL 8 or MariaDB 10.0.5+.
	 */
	public function applySorting(Fluent $data, string $order): void
	{
		if ($this->naturalSort) {
			$data->orderBy("REGEXP_SUBSTR(%n, '^[^0-9]*') {$order}", $this->name)
				->orderBy("CAST(REGEXP_SUBSTR(%n, '[0-9]+') AS UNSIGNED) {$order}", $this->name);
		}

		$data->orderBy("%n {$order}", $this->name);
	}


	/** Sets Bootstrap text alignment for this column. */
	public function setAlign(string $align): static
	{
		if (!in_array($align, [self::AlignLeft, self::AlignCenter, self::AlignRight], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid column alignment "%s".', $align));
		}

		$this->align = $align;
		return $this;
	}


	public function alignLeft(): static
	{
		return $this->setAlign(self::AlignLeft);
	}


	public function alignCenter(): static
	{
		return $this->setAlign(self::AlignCenter);
	}


	public function alignRight(): static
	{
		return $this->setAlign(self::AlignRight);
	}


	public function getAlignClass(): string
	{
		return 'text-' . $this->align;
	}


	/** Leaves the column out of the CSV export, e.g. a column of buttons. */
	public function setExportable(bool $exportable = true): static
	{
		$this->exportable = $exportable;
		return $this;
	}


	public function isExportable(): bool
	{
		return $this->exportable;
	}


	/** Set by the grid before it renders or exports, for the texts a column translates itself. */
	public function setTranslator(?Translator $translator): static
	{
		$this->translator = $translator;
		return $this;
	}


	/**
	 * The value of the cell in the CSV export instead of the text the grid shows: the callback gets the value of the
	 * column and the row, as a formatter, and returns the data, e.g. a name without the avatar of the cell, a path
	 * without its HTML, a number instead of a badge.
	 * @param Closure(mixed, array<string, mixed>): mixed $formatter
	 */
	public function setExportFormatter(Closure $formatter): static
	{
		$this->exportFormatter = $formatter;
		return $this;
	}


	public function hasExportFormatter(): bool
	{
		return $this->exportFormatter !== null;
	}


	/**
	 * The value of the cell for the CSV export: of the export formatter, otherwise the text the grid shows.
	 * @param array<string, mixed> $row
	 */
	public function exportCell(array $row): string
	{
		if ($this->exportFormatter !== null) {
			$value = ($this->exportFormatter)($row[$this->name] ?? null, $row);
			return self::collapse(is_scalar($value) || $value instanceof Stringable ? (string) $value : '');
		}

		return self::htmlToText($this->renderCell($row));
	}


	/**
	 * Renders a cell value for a given row.
	 * @param array<string, mixed> $row
	 */
	abstract public function renderCell(array $row): string;


	/**
	 * The text of rendered HTML as a reader gets it: without the parts hidden from them (aria-hidden="true", e.g. the
	 * initials of an avatar, an icon, the type of a file shown as a badge), its elements apart (two spans that only a
	 * margin of CSS separates are two words), the white space collapsed.
	 */
	protected static function htmlToText(string $html): string
	{
		if (!str_contains($html, '<')) {
			return self::collapse(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		}

		$dom = new DOMDocument;
		$dom->loadHTML(
			'<?xml encoding="UTF-8"><div>' . $html . '</div>',
			LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR,
		);
		return self::collapse(self::nodeText($dom));
	}


	/** The text of a node, a space at the edges of each element and instead of a hidden one. */
	private static function nodeText(DOMNode $node): string
	{
		if ($node instanceof DOMText) {
			return $node->data;
		}

		if ($node instanceof DOMElement && $node->getAttribute('aria-hidden') === 'true') {
			return ' ';
		}

		$text = '';
		foreach ($node->childNodes as $child) {
			$text .= self::nodeText($child);
		}

		return $node instanceof DOMElement ? ' ' . $text . ' ' : $text;
	}


	private static function collapse(string $text): string
	{
		return trim((string) preg_replace('#\s+#u', ' ', $text));
	}
}
