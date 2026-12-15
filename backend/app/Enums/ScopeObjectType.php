<?php

namespace App\Enums;

/**
 * Type d'un objet du périmètre (engagement-4 et engagement-7, 11.07, 14.01) :
 * chaque type a sa table de détail. Les sous-modules physiques, radio et
 * ingénierie sociale viendront en V2.
 */
enum ScopeObjectType: string
{
	/** Machine : adresse IP ou plage CIDR, nom, système (table scope_hosts). */
	case Host = 'host';

	/** Service d'une machine : protocole, port, nom, version (table scope_services). */
	case Service = 'service';

	/** Compte de test : identifiant et rôle, sans secret (table scope_accounts). */
	case Account = 'account';

	/** Application web, API ou mobile (table scope_applications). */
	case Application = 'application';

	/** Ressource cloud ou SaaS (table scope_cloud_resources). */
	case CloudResource = 'cloud_resource';

	/**
	 * Nom de la relation Eloquent du détail sur ScopeObject.
	 *
	 * @return string
	 */
	public function relation(): string
	{
		return match ($this) {
			self::CloudResource => 'cloudResource',
			default => $this->value,
		};
	}

	/**
	 * Sous-module du périmètre auquel appartient le type : le réseau est toujours
	 * actif, les applications et le cloud s'activent test par test.
	 *
	 * @return ScopeModule
	 */
	public function module(): ScopeModule
	{
		return match ($this) {
			self::Application => ScopeModule::Applications,
			self::CloudResource => ScopeModule::Cloud,
			default => ScopeModule::Network,
		};
	}
}
