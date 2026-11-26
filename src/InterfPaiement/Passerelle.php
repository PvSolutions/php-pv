<?php

namespace Pv\InterfPaiement ;

/**
 * Base des passerelles à redirection vérifiées côté serveur (CinetPay, FedaPay…).
 *
 * L'interface fille fournit :
 *  - SoumetTransaction : création du paiement chez le prestataire, puis redirection (état paiement_en_attente) ;
 *  - InterrogeStatut : appel serveur à serveur de l'API de statut, ramené à un StatutPasserelle ;
 *  - TraiteNotification : contrôle de la notification puis TraiteNotificationTransaction($idTransaction).
 * Cette base gère le retour du client (page d'attente), la décision (montant, devise, référence contrôlés),
 * l'expiration, la tâche de contrôle et un verrou par transaction (notification et retour simultanés).
 * Le contenu posté par le navigateur ou par la notification n'est jamais pris pour preuve de paiement.
 */
class Passerelle extends InterfPaiement
{
	/** Adresse de l'API (modifiable pour un serveur de test) */
	public $UrlApi = "" ;
	/** Délai des appels à l'API, en secondes */
	public $DelaiHttp = 20 ;
	/** Au-delà (heures), un paiement toujours en attente chez le prestataire est expiré */
	public $DelaiExpirTransact = 24 ;
	/** Au-delà (heures), une transaction jamais transmise au prestataire est expirée */
	public $DelaiExpirNonSoumise = 1 ;
	/** Page d'attente au retour du client : rafraîchissement (secondes) et nombre d'essais */
	public $IntervalleAttente = 5 ;
	public $MaxEssaisAttente = 24 ;
	protected $FichVerrou = null ;
	protected $CheminVerrou = "" ;
	/** @var StatutPasserelle|null dernière vérification */
	protected $DerniereVerif = null ;

	protected function CreeTransaction()
	{
		return new TransactionPasserelle() ;
	}
	/** Nom du prestataire pour les messages */
	public function LibellePrestataire()
	{
		return $this->NomFournisseur() ;
	}
	public function UrlPaiementNotif()
	{
		return $this->UrlRacine()."?".$this->NomParamResultat."=".urlencode($this->ValeurParamNotifie) ;
	}
	public function UrlPaiementRetour()
	{
		return $this->UrlRacine()."?".$this->NomParamResultat."=".urlencode($this->ValeurParamTermine)."&idTransact=".urlencode($this->_Transaction->IdTransaction) ;
	}
	protected function CreeClientHttp()
	{
		$client = new ClientHttp() ;
		$client->Delai = $this->DelaiHttp ;
		return $client ;
	}
	/** Identifiants renseignés après la construction (configuration de l'application) : à recopier dans le compte */
	protected function SynchroniseCompte()
	{
	}
	/** Coordonnées du client (nom, e-mail, téléphone…) : à compléter par l'application */
	protected function CompleteClient(& $transaction)
	{
	}
	/** Le paiement a été créé chez le prestataire (sinon, rien à lui demander) */
	protected function EstTransmise()
	{
		return $this->_Transaction->JetonPaiement != "" ;
	}
	/**
	 * Statut auprès du prestataire.
	 *
	 * @return StatutPasserelle|null null si le prestataire n'a pas pu répondre
	 */
	protected function InterrogeStatut()
	{
		return null ;
	}
	/** Après une vérification qui a tranché (suivi propre au prestataire) */
	protected function ApresVerification($statut)
	{
	}

	// ----- Décision -----

	/**
	 * Interroge le prestataire et met à jour l'état : paiement_reussi, paiement_echoue, paiement_annule,
	 * paiement_exception (montant, devise ou référence différents), paiement_expire ; sinon l'état reste en attente.
	 */
	protected function VerifieStatut()
	{
		$this->SynchroniseCompte() ;
		$t = $this->_Transaction ;
		$age = intval(date("U")) - intval($t->TimestampCreation) ;
		if(! $this->EstTransmise())
		{
			// Jamais transmise (initialisation refusée, ou client parti avant la redirection)
			if(! in_array($this->_EtatExecution->Id, $this->EtatsFinals) && $t->TimestampCreation > 0 && $age > $this->DelaiExpirNonSoumise * 3600)
			{
				$this->DefinitEtatExecution("paiement_expire", "Transaction jamais transmise à ".$this->LibellePrestataire()) ;
			}
			return ;
		}
		$s = $this->InterrogeStatut() ;
		$this->DerniereVerif = $s ;
		if($s === null)
		{
			return ;
		}
		if($s->Statut == StatutPasserelle::REUSSI)
		{
			if($s->MoyenPaiement != "") { $t->MoyenPaiement = $s->MoyenPaiement ; }
			if($s->DatePaiement != "") { $t->DatePaiement = $s->DatePaiement ; }
			$ecart = $this->EcartPaiement($s) ;
			if($ecart == "")
			{
				$this->DefinitEtatExecution("paiement_reussi") ;
			}
			else
			{
				$this->DefinitEtatExecution("paiement_exception", $ecart) ;
			}
		}
		elseif($s->Statut == StatutPasserelle::ECHOUE)
		{
			$this->DefinitEtatExecution("paiement_echoue", "Paiement refusé (".$s->Message.")") ;
		}
		elseif($s->Statut == StatutPasserelle::ANNULE)
		{
			$this->DefinitEtatExecution("paiement_annule", "Paiement annulé (".$s->Message.")") ;
		}
		elseif($t->TimestampCreation > 0 && $age > $this->DelaiExpirTransact * 3600)
		{
			$this->DefinitEtatExecution("paiement_expire", "Aucune confirmation après ".$this->DelaiExpirTransact." h (".$s->Message.")") ;
		}
		else
		{
			// En attente du client : on attend la notification ou le prochain contrôle
			$this->_EtatExecution->MessageErreur = $s->Message ;
			return ;
		}
		$this->ApresVerification($s) ;
	}
	/**
	 * Écart entre le paiement déclaré réussi et la transaction attendue ("" si conforme).
	 *
	 * @param StatutPasserelle $s
	 */
	protected function EcartPaiement($s)
	{
		$t = $this->_Transaction ;
		if($s->Reference != "" && $s->Reference != $t->IdTransaction)
		{
			return "Référence différente : reçu ".$s->Reference.", attendu ".$t->IdTransaction ;
		}
		if($s->Montant === null || intval($s->Montant) != intval($t->Montant))
		{
			return "Montant différent : reçu ".(($s->Montant === null) ? "?" : intval($s->Montant)).", attendu ".intval($t->Montant)." ".$t->Monnaie ;
		}
		if($s->Devise != "" && strtoupper($s->Devise) != strtoupper($t->Monnaie))
		{
			return "Devise différente : reçu ".$s->Devise.", attendu ".$t->Monnaie ;
		}
		return "" ;
	}

	// ----- Chargement et verrou d'une transaction -----

	protected function ChargeTransaction($idTransaction)
	{
		$idTransaction = trim((string) $idTransaction) ;
		if($idTransaction == "")
		{
			return false ;
		}
		$bd = $this->CreeBdTransaction() ;
		$lgn = $bd->FetchSqlRow(
			"select * from ".$bd->EscapeTableName($this->NomTableTransaction)." where id_transaction=".$bd->ParamPrefix."id and nom_interf_paiemt=".$bd->ParamPrefix."nom",
			array("id" => $idTransaction, "nom" => $this->NomElementApplication)
		) ;
		if(! is_array($lgn) || count($lgn) == 0)
		{
			return false ;
		}
		$this->_Transaction = $this->CreeTransaction() ;
		$this->_Transaction->ImporteParLgn($lgn) ;
		$this->_EtatExecution->Id = $lgn["id_etat"] ;
		$this->_EtatExecution->TimestampCapt = $lgn["timestamp_etat"] ;
		$this->_EtatExecution->MessageErreur = $lgn["msg_erreur_etat"] ;
		return true ;
	}
	/**
	 * Notre identifiant de transaction d'après l'identifiant du prestataire (ReferencePrestataire).
	 *
	 * @return string "" si introuvable
	 */
	protected function IdTransactionParReference($reference)
	{
		$reference = (string) $reference ;
		if($reference == "")
		{
			return "" ;
		}
		$bd = $this->CreeBdTransaction() ;
		$motif = '%"ReferencePrestataire";s:'.strlen($reference).':"'.$reference.'";%' ;
		$lgn = $bd->FetchSqlRow(
			"select id_transaction from ".$bd->EscapeTableName($this->NomTableTransaction)." where nom_interf_paiemt=".$bd->ParamPrefix."nom and contenu_brut like ".$bd->ParamPrefix."motif",
			array("nom" => $this->NomElementApplication, "motif" => $motif)
		) ;
		return (is_array($lgn) && isset($lgn["id_transaction"])) ? (string) $lgn["id_transaction"] : "" ;
	}
	/**
	 * Sérialise le traitement d'une même transaction (notification et retour du client simultanés).
	 * Le verrou est libéré à la fin du script ou au verrou suivant.
	 */
	protected function Verrouille($idTransaction, $bloquant=true)
	{
		$chemin = sys_get_temp_dir()."/pv_paie_".md5($this->NomElementApplication."|".$idTransaction).".lock" ;
		if($this->FichVerrou !== null && $this->CheminVerrou == $chemin)
		{
			return true ;
		}
		$f = @fopen($chemin, "c") ;
		if($f === false)
		{
			return true ;
		}
		if(! flock($f, $bloquant ? LOCK_EX : (LOCK_EX | LOCK_NB)))
		{
			fclose($f) ;
			return false ;
		}
		$this->Deverrouille() ;
		$this->FichVerrou = $f ;
		$this->CheminVerrou = $chemin ;
		return true ;
	}
	protected function Deverrouille()
	{
		if($this->FichVerrou !== null)
		{
			flock($this->FichVerrou, LOCK_UN) ;
			fclose($this->FichVerrou) ;
			$this->FichVerrou = null ;
			$this->CheminVerrou = "" ;
		}
	}
	/** Le paiement est acquis (ou à examiner) : plus besoin de redemander au prestataire */
	protected function EtatAcquis()
	{
		return in_array($this->_EtatExecution->Id, array("paiement_reussi", "paiement_exception")) ;
	}

	// ----- Notification serveur à serveur -----

	/**
	 * Suite commune d'une notification authentifiée : statut redemandé au prestataire, confirmation sans navigateur.
	 *
	 * @param string $idTransaction notre identifiant
	 * @param int $codeInconnue code HTTP renvoyé si la transaction est inconnue
	 */
	protected function TraiteNotificationTransaction($idTransaction, $codeInconnue=404)
	{
		$this->Verrouille($idTransaction) ;
		if(! $this->ChargeTransaction($idTransaction))
		{
			$this->Journalise("notification ".$idTransaction." : transaction inconnue") ;
			$this->RepondNotification($codeInconnue, "Transaction inconnue") ;
			return ;
		}
		if(! $this->EtatAcquis())
		{
			$this->VerifieStatut() ;
			if(in_array($this->_EtatExecution->Id, $this->EtatsFinals))
			{
				$this->ConfirmeSelonEtatModeServeur() ;
			}
		}
		$this->RepondNotification(200) ;
	}

	// ----- Retour du client -----

	protected function RestaureTransactionEnCours()
	{
		$this->DetermineResultatPaiement() ;
		if($this->ValeurParamResultat == "")
		{
			return ;
		}
		$idTransaction = \Pv\Misc::_GET_def("idTransact") ;
		if($idTransaction == "")
		{
			$idTransaction = \Pv\Misc::_POST_def("transaction_id") ;
		}
		if($idTransaction == "")
		{
			$this->RestaureTransactionSession() ;
			$idTransaction = $this->_Transaction->IdTransaction ;
		}
		$this->Verrouille($idTransaction) ;
		if(! $this->ChargeTransaction($idTransaction))
		{
			$this->_EtatExecution->Id = "transaction_invalide" ;
			$this->_EtatExecution->MessageErreur = "Transaction introuvable" ;
			$this->AfficheErreurHtml() ;
			exit ;
		}
		if(! $this->EtatAcquis())
		{
			$this->VerifieStatut() ;
		}
	}
	protected function TransactionEnCours()
	{
		return 0 ;
	}
	protected function ConfirmeTransactionEnAttente()
	{
		$essai = max(0, intval(\Pv\Misc::_GET_def("essai"))) ;
		$urlSuivante = ($essai < $this->MaxEssaisAttente) ? $this->UrlPaiementRetour()."&essai=".($essai + 1) : "" ;
		echo $this->CtnPageAttente($urlSuivante) ;
	}
	/**
	 * Page affichée tant que le prestataire n'a pas tranché.
	 *
	 * @param string $urlSuivante URL de rafraîchissement ; vide quand on cesse d'attendre
	 */
	/** Consigne à rappeler au client sur la page d'attente (ex. valider sur son téléphone) ; vide par défaut */
	public function MessageAttente()
	{
		return "" ;
	}
	protected function CtnPageAttente($urlSuivante)
	{
		return '<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
'.(($urlSuivante != "") ? '<meta http-equiv="refresh" content="'.intval($this->IntervalleAttente).';url='.htmlspecialchars($urlSuivante).'">' : '').'
<title>'.htmlspecialchars($this->Titre).'</title>
</head>
<body align="center">
<h3>'.htmlspecialchars($this->Titre).'</h3>
'.(($this->MessageAttente() != "") ? '<p><strong>'.htmlspecialchars($this->MessageAttente()).'</strong></p>' : '').'
<p>'.(($urlSuivante != "") ? 'V&eacute;rification de votre paiement en cours, veuillez patienter...' : 'Votre paiement est en cours de confirmation. Il sera pris en compte d&egrave;s sa validation.').'</p>
</body>
</html>' ;
	}

	// ----- Tâche de contrôle -----

	protected function ControleTransactionEnAttente()
	{
		if(! $this->Verrouille($this->_Transaction->IdTransaction, false))
		{
			return ;
		}
		$this->VerifieStatut() ;
	}
}
