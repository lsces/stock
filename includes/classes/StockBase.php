<?php
/**
 * Abstract base for StockAssembly and StockComponent.
 *
 * Provides supplier xref enrichment with contact titles.
 *
 * @package stock
 */
namespace Bitweaver\Stock;

use Bitweaver\KernelTools;
use Bitweaver\Liberty\LibertyContent;

defined( 'STOCKASSEMBLY_CONTENT_TYPE_GUID' )  || define( 'STOCKASSEMBLY_CONTENT_TYPE_GUID',  'stockassembly' );
defined( 'STOCKCOMPONENT_CONTENT_TYPE_GUID' ) || define( 'STOCKCOMPONENT_CONTENT_TYPE_GUID', 'stockcomponent' );

#[\AllowDynamicProperties]
abstract class StockBase extends LibertyContent
{
	/** @return string  Service key used by LibertyContent service hooks (always 'stock'). */
	abstract public static function getServiceKey();

	/** The supplier group's own add form (add_sup_group.tpl) is a plain form, so the add dialog can show it. */
	public function xrefAddInDialog( ?string $pTemplate = null ): bool {
		return $pTemplate === 'sup';
	}

	/** A supplier row without a supplier means nothing: refused here, whichever page or dialog it came from. */
	public function storeXref( &$pParamHash ): bool {
		if( ( $pParamHash['item'] ?? '' ) === '#SUP' && !$this->verifyId( $pParamHash['xref'] ?? 0 ) ) {
			$this->mErrors['supplier'] = KernelTools::tra( 'Please select a supplier.' );
			return false;
		}
		return parent::storeXref( $pParamHash );
	}

	/**
	 * Load xref groups then enrich the 'supplier' group by resolving each contact
	 * content_id (xref column) to the contact's lc.title.
	 */
	public function loadXrefInfo(): void {
		if( !$this->verifyId( $this->mContentId ) ) {
			// A record not saved yet (the create page) has no xref rows to load.
			$this->mXrefInfo = null;
			return;
		}
		$this->mXrefInfo = $this->xrefType()->loadContent( (int)$this->mContentId );
		if( empty( $this->mXrefInfo ) ) return;
		$supplierGroup = $this->mXrefInfo->mGroups['supplier'] ?? null;
		if( !$supplierGroup || empty( $supplierGroup->mXrefs ) ) return;
		$contactIds = array_values( array_unique( array_filter( array_column( $supplierGroup->mXrefs, 'xref' ) ) ) );
		if( !$contactIds ) return;
		$contacts = $this->mDb->getAssoc(
			"SELECT lc.`content_id`, lc.`title` FROM `".BIT_DB_PREFIX."liberty_content` lc WHERE lc.`content_id` IN (".implode( ',', array_fill( 0, count( $contactIds ), '?' ) ).")",
			$contactIds
		);
		foreach( $supplierGroup->mXrefs as &$row ) {
			if( !empty( $row['xref'] ) && isset( $contacts[$row['xref']] ) ) {
				$row['xref_title'] = $contacts[$row['xref']];
			}
		}
		unset( $row );
	}

	/**
	 * Enrich a single xref display row with resolved title data.
	 *
	 * Base implementation handles the 'supplier' group (contact title and the picker's lookup).
	 * Subclasses override to add component title / pack size for BOM rows.
	 *
	 * @param array $pXrefInfo  Xref display row; modified in place.
	 */
	public function enrichXrefDisplay( array &$pXrefInfo ): void {
		parent::enrichXrefDisplay( $pXrefInfo );
		// A supplier row links to a contact: where liberty's link picker searches for one (the businesses in the stock supplier list).
		if( ( $pXrefInfo['template'] ?? '' ) === 'sup' ) {
			$pXrefInfo['lookup'] = [
				'url'    => CONTACT_PKG_URL.'includes/lookup_contact.php',
				'params' => [ 'list' => 'stock' ],
				'label'  => 'Supplier',
				'help'   => 'A business in the stock supplier list.',
			];
		}
		if( !empty( $pXrefInfo['xref'] ) && ( $pXrefInfo['x_group'] ?? '' ) === 'supplier' ) {
			if( $contact = $this->mDb->getRow(
				"SELECT lc.`title` FROM `".BIT_DB_PREFIX."liberty_content` lc WHERE lc.`content_id` = ?",
				[ (int)$pXrefInfo['xref'] ]
			) ) {
				$pXrefInfo['xref_title'] = $contact['title'];
			}
		}
	}

	/** @return bool TRUE when the 'is_public' preference is set to 'y'. */
	public function isPublic() {
		if( $this->isValid() ) {
			return $this->getPreference( 'is_public' ) == 'y';
		}
		return false;
	}

}