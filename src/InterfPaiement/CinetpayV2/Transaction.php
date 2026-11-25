<?php

namespace Pv\InterfPaiement\CinetpayV2 ;

class Transaction extends \Pv\InterfPaiement\Transaction
{
	public $Monnaie = 'XOF' ;
	public $DatePaiement = "" ;
	public $Msisdn = "" ;
	public $Indicatif = "" ;
	public $ApiKey = "" ;
	public $SiteId = "" ;
	public $Channels = "ALL" ;
	public $CustomerId = "" ;
	public $CustomerName = "" ;
	public $CustomerSurname = "" ;
	public $CustomerPhoneNumber = "" ;
	public $CustomerEmail = "" ;
	public $CustomerAddress = "" ;
	public $CustomerCity = "" ;
	public $CustomerCountry = "US" ;
	public $CustomerState = "AL" ;
	public $CustomerZipCode = "" ;
	/** Horodatage de création (pour expirer les paiements restés sans réponse) */
	public $TimestampCreation = 0 ;
	/** Jeton de paiement renvoyé par CinetPay à l'initialisation */
	public $JetonPaiement = "" ;
	/** Moyen utilisé (OM, MOMO, FLOOZ, WAVE, VISAM…), d'après la vérification */
	public $MoyenPaiement = "" ;
	public function __construct()
	{
		parent::__construct() ;
		$this->TimestampCreation = intval(date("U")) ;
	}
	public function ImporteParLgn($lgn)
	{
		parent::ImporteParLgn($lgn) ;
		if($lgn["contenu_brut"] != '')
		{
			$transactTemp = @unserialize($lgn["contenu_brut"]) ;
			if($transactTemp instanceof Transaction)
			{
				$this->TimestampCreation = intval($transactTemp->TimestampCreation) ;
				$this->JetonPaiement = (string) $transactTemp->JetonPaiement ;
				$this->MoyenPaiement = (string) $transactTemp->MoyenPaiement ;
				$this->Channels = (string) $transactTemp->Channels ;
			}
		}
	}
}
