<?php

namespace Pv\InterfPaiement\Hub2 ;

class Transaction extends \Pv\InterfPaiement\TransactionPasserelle
{
	public $Monnaie = 'XOF' ;
	/** Référence client transmise à Hub2 (customerReference) */
	public $ReferenceClient = "" ;
	/** Opérateur et numéro choisis par le client */
	public $Fournisseur = "" ;
	public $Numero = "" ;
	/** Dernière consigne de Hub2 (USSD, OTP…) à rappeler au client */
	public $MessageAction = "" ;
	protected function ChampsConserves()
	{
		return array_merge(parent::ChampsConserves(), array("ReferenceClient", "Fournisseur", "Numero", "MessageAction")) ;
	}
}
