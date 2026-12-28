<?php
/**
 * @package stock
 * @subpackage classes
 */

namespace Bitweaver\Stock;

use Bitweaver\KernelTools;
use Bitweaver\Liberty\LibertyXref;

/**
 * The component lines of a stock record: a movement's items and an assembly's bill of material are the same rows (an xref under
 * SGL, PRT, SHT or VOL pointing at a component), so adding one is shared.
 */
trait ComponentLines {
	/** The quantity types a line can be added under, with their labels. */
	public const LINE_TYPES = [ 'SGL' => 'Single unit', 'PRT' => 'Part', 'SHT' => 'Sheet', 'VOL' => 'Volume' ];

	/** How far apart new lines are placed; an assembly leaves room between its lines to put others in. */
	protected function lineStep(): int {
		return 1;
	}

	/**
	 * Add one component line to this record (a movement, or an assembly's bill of material): an xref row under the quantity type (SGL, PRT, SHT or VOL) pointing at the
	 * component, in the next free position, a step of lineStep() after the last. Used by the inline add on the edit page and by the older add pages.
	 *
	 * @param  int         $pComponentId  the component's content_id
	 * @param  string      $pItem         one of LINE_TYPES' keys
	 * @param  string      $pQuantity     the quantity as typed; a number above 0
	 * @param  string|null $pRefs         reference designators
	 * @param  string|null $pNote         a note on the line
	 * @param  int|null    $pEntryDate    the entry_date to stamp on the line, tying it to the kit it was made for (see StockMovement)
	 * @return bool  false, with mErrors set, when the line was not stored
	 */
	public function addComponentLine( int $pComponentId, string $pItem, string $pQuantity, ?string $pRefs = null, ?string $pNote = null, ?int $pEntryDate = null ): bool {
		$item = strtoupper( trim( $pItem ) );
		if( !isset( self::LINE_TYPES[$item] ) ) {
			$item = 'SGL';
		}
		$quantity = trim( $pQuantity );
		if( !is_numeric( $quantity ) || (float)$quantity <= 0 ) {
			$this->mErrors['quantity'] = KernelTools::tra( 'Quantity must be a number above 0.' );
			return false;
		}
		$nextXorder = (int)$this->mDb->getOne(
			"SELECT COALESCE( MAX(x.`xorder`) + ".$this->lineStep().", 1 ) FROM `".BIT_DB_PREFIX."liberty_xref` x
			 WHERE x.`content_id` = ? AND x.`item` IN ('SGL','PRT','SHT','VOL')",
			[ $this->mContentId ]
		) ?: 1;
		$xref = new LibertyXref();
		$xref->mContentTypeGuid = $this->mContentTypeGuid;
		$pHash = [
			'content_id' => $this->mContentId,
			'item'       => $item,
			'xorder'     => $nextXorder,
			'xref'       => $pComponentId,
			'xkey'       => $quantity,
			'xkey_ext'   => trim( (string)$pRefs ) ?: null,
			'edit'       => trim( (string)$pNote ) ?: null,
		];
		if( $pEntryDate !== null ) {
			$pHash['entry_date'] = $pEntryDate;
		}
		if( !$xref->store( $pHash ) ) {
			$this->mErrors['line'] = KernelTools::tra( 'Failed to store BOM entry.' );
			return false;
		}
		return true;
	}
}
