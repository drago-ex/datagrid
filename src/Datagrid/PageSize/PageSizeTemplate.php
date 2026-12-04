<?php declare(strict_types=1);

namespace Drago\Datagrid\PageSize;

use Nette\Bridges\ApplicationLatte\Template;


class PageSizeTemplate extends Template
{
	/** Filled by Nette, which sets a default variable only into a property the template class declares. */
	public PageSizeControl $control;

	/** @var array<int, string> */
	public array $items;

	public int $currentSize;

	public int $totalItems;
}
