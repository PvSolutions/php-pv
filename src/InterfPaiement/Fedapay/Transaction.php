<?php

namespace Pv\InterfPaiement\Fedapay ;

class Transaction extends \Pv\InterfPaiement\TransactionPasserelle
{
	public $Monnaie = 'XOF' ;
	public $ClientPrenom = "" ;
	public $ClientNom = "" ;
	public $ClientEmail = "" ;
	/** Numéro sans indicatif international */
	public $ClientTelephone = "" ;
	/** Pays du numéro (code ISO à 2 lettres, en minuscules) */
	public $ClientPaysTelephone = "ci" ;
}
