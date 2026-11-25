<?php

namespace Pv\InterfPaiement ;

/**
 * Transaction d'une passerelle à redirection (CinetPay, FedaPay…) : champs conservés en base
 * (contenu_brut) entre l'initialisation, la notification, le retour du client et la tâche de contrôle.
 */
class TransactionPasserelle extends Transaction
{
	/** Horodatage de création (pour expirer les paiements restés sans réponse) */
	public $TimestampCreation = 0 ;
	/** Jeton de paiement renvoyé par le prestataire */
	public $JetonPaiement = "" ;
	/** Identifiant de la transaction chez le prestataire, quand il diffère du nôtre */
	public $ReferencePrestataire = "" ;
	/** Moyen utilisé (OM, MOMO, WAVE, carte…), d'après la vérification */
	public $MoyenPaiement = "" ;
	public $DatePaiement = "" ;
	public function __construct()
	{
		parent::__construct() ;
		$this->TimestampCreation = intval(date("U")) ;
	}
	/** Champs restaurés depuis contenu_brut, en plus de Cfg */
	protected function ChampsConserves()
	{
		return array("TimestampCreation", "JetonPaiement", "ReferencePrestataire", "MoyenPaiement", "DatePaiement") ;
	}
	public function ImporteParLgn($lgn)
	{
		parent::ImporteParLgn($lgn) ;
		if($lgn["contenu_brut"] != '')
		{
			$transactTemp = @unserialize($lgn["contenu_brut"]) ;
			if($transactTemp instanceof TransactionPasserelle)
			{
				foreach($this->ChampsConserves() as $champ)
				{
					if(property_exists($transactTemp, $champ))
					{
						$this->$champ = $transactTemp->$champ ;
					}
				}
				$this->TimestampCreation = intval($this->TimestampCreation) ;
			}
		}
	}
}
