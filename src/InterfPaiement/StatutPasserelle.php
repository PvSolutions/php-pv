<?php

namespace Pv\InterfPaiement ;

/**
 * Statut d'un paiement tel que renvoyé par l'API du prestataire, ramené à quatre cas.
 */
class StatutPasserelle
{
	const REUSSI = "reussi" ;
	const ECHOUE = "echoue" ;
	const ANNULE = "annule" ;
	const ATTENTE = "attente" ;
	public $Statut = self::ATTENTE ;
	/** Montant encaissé d'après le prestataire (null : inconnu) */
	public $Montant = null ;
	/** Devise d'après le prestataire (vide : non communiquée) */
	public $Devise = "" ;
	/** Notre identifiant de transaction, quand le prestataire le renvoie (vide : non communiqué) */
	public $Reference = "" ;
	public $Message = "" ;
	public $MoyenPaiement = "" ;
	public $DatePaiement = "" ;
	/** @var array<string,mixed> réponse brute */
	public $Brut = array() ;
}
