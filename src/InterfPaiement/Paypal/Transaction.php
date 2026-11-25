<?php

namespace Pv\InterfPaiement\Paypal ;

class Transaction extends \Pv\InterfPaiement\TransactionPasserelle
{
	public $Langage = "fr" ;
	/** Montant et devise réellement demandés à PayPal (après conversion, ex. XOF -> EUR) */
	public $MontantPaiement = "" ;
	public $DevisePaiement = "" ;
	public $ClientPrenom = "" ;
	public $ClientNom = "" ;
	public $ClientEmail = "" ;
	protected function ChampsConserves()
	{
		return array_merge(parent::ChampsConserves(), array("MontantPaiement", "DevisePaiement")) ;
	}
}
