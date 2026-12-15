<?php

namespace App\Enums;

/**
 * Type d'une ressource cloud ou SaaS du périmètre (engagement-7, 11.07).
 */
enum CloudResourceKind: string
{
	/** Compte (AWS), abonnement (Azure) ou projet (GCP). */
	case Account = 'account';

	/** Tenant d'identité (Entra ID, Google Workspace…). */
	case IdentityTenant = 'identity_tenant';

	/** Cluster Kubernetes. */
	case KubernetesCluster = 'kubernetes_cluster';

	/** Registre de conteneurs. */
	case ContainerRegistry = 'container_registry';

	/** Chaîne CI/CD. */
	case CiCd = 'ci_cd';

	/** Service SaaS. */
	case SaasService = 'saas_service';
}
