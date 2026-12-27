<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\DB;

/**
 * Names of the virtual database domains used by MediaWiki core.
 *
 * A virtual domain lets a group of tables be moved to another database or
 * cluster through $wgVirtualDomainsMapping. Pass one of these constants to
 * IConnectionProvider::getReplicaDatabase() or getPrimaryDatabase() when
 * querying those tables.
 *
 * @see MainConfigSchema::VirtualDomainsMapping
 * @since 1.48
 * @ingroup Database
 */
final class VirtualDomains {
	/**
	 * The link tables: pagelinks, templatelinks, imagelinks, categorylinks,
	 * externallinks, iwlinks, langlinks, existencelinks, and linktarget.
	 */
	public const LINKS = 'virtual-links';
}
