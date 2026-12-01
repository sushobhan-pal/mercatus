<?php
/**
 * The attribute limits the API layer documents, re-exported from the domain (ARCH-2).
 *
 * @package Mercatus\Core
 */

declare( strict_types=1 );

namespace Mercatus\Core\Catalog\Application;

use Mercatus\Core\Catalog\Domain\AttributeInput;
use Mercatus\Core\Catalog\Domain\AttributeTiers;
use Mercatus\Core\Catalog\Domain\MultiSelectAttributeType;
use Mercatus\Core\Catalog\Domain\NumberAttributeType;
use Mercatus\Core\Catalog\Domain\SelectAttributeType;
use Mercatus\Core\Catalog\Domain\YesNoAttributeType;

/**
 * Routes describe their arguments with these, so the API and the checks agree.
 */
final class AttributeFields {

	public const TYPES = array( SelectAttributeType::NAME, MultiSelectAttributeType::NAME, NumberAttributeType::NAME, YesNoAttributeType::NAME );

	public const NAME_MAX = AttributeInput::NAME_MAX;

	public const UNIT_MAX = AttributeInput::UNIT_MAX;

	public const MAP_MAX = AttributeInput::MAP_MAX;

	public const SLUG_MAX = AttributeTiers::SLUG_MAX;
}
