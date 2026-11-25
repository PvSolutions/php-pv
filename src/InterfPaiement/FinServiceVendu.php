<?php

namespace Pv\InterfPaiement ;

/**
 * Levée par un service vendu à la place d'une redirection ou d'une boîte de dialogue
 * quand la confirmation tourne côté serveur (notification d'un prestataire, tâche de contrôle) :
 * aucun navigateur n'attend de réponse, l'interface de paiement l'intercepte et poursuit.
 */
class FinServiceVendu extends \Exception
{
}
