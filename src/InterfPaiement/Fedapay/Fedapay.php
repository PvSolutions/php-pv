<?php

namespace Pv\InterfPaiement\Fedapay ;

/**
 * FedaPay (API v1), en redirection vers la page de paiement FedaPay :
 * Mobile Money (Orange, MTN, Moov, Wave selon le pays) et cartes.
 *
 * Déroulement (le reste est commun, voir \Pv\InterfPaiement\Passerelle) :
 *  1. SoumetTransaction : POST {UrlApi}/transactions puis POST {UrlApi}/transactions/{id}/token,
 *     redirection vers l'URL de paiement renvoyée. Clé secrète jamais envoyée au navigateur.
 *  2. Webhook (?resultat=notifie) : en-tête X-FEDAPAY-SIGNATURE « t=…,s=… » vérifié (HMAC SHA-256 de
 *     « t.corps brut » avec le secret du webhook) si le secret est renseigné, puis statut redemandé
 *     (GET {UrlApi}/transactions/{id}). Réponse 200, y compris pour un événement ignoré : FedaPay
 *     désactive un webhook après des échecs répétés.
 *  3. Retour du client (callback_url) et tâche ctrlTransacts : statut redemandé à FedaPay.
 * Un paiement n'est réussi que si FedaPay le déclare approuvé avec le montant, la devise et notre référence.
 */
class Fedapay extends \Pv\InterfPaiement\Passerelle
{
	const URL_API_SANDBOX = "https://sandbox-api.fedapay.com/v1" ;
	const URL_API_LIVE = "https://api.fedapay.com/v1" ;
	/** Clé secrète de l'API (sk_sandbox_… ou sk_live_…) */
	public $CleSecrete = "" ;
	/** Secret du webhook (wh_…). Vide : seule la vérification de statut fait foi. */
	public $CleWebhook = "" ;
	/** "sandbox" ou "live" : détermine UrlApi quand elle n'est pas renseignée */
	public $Environnement = "sandbox" ;
	/** Écart maximal (secondes) entre l'horodatage signé du webhook et l'heure du serveur ; 0 : pas de contrôle */
	public $ToleranceSignature = 300 ;
	public $Titre = "FedaPay" ;
	public $TitreSoumetFormPaiement = "Paiement par FedaPay" ;
	/** Statuts FedaPay d'un paiement encaissé (y compris remboursé ensuite, à traiter à part) */
	public $StatutsReussis = array('approved', 'transferred', 'refunded', 'approved_partially_refunded', 'transferred_partially_refunded') ;
	public $StatutsEchoues = array('declined', 'failed') ;
	public $StatutsAnnules = array('canceled', 'cancelled', 'expired') ;
	public function NomFournisseur()
	{
		return "fedapay" ;
	}
	public function LibellePrestataire()
	{
		return "FedaPay" ;
	}
	protected function CreeTransaction()
	{
		return new \Pv\InterfPaiement\Fedapay\Transaction() ;
	}
	protected function CreeCompteMarchand()
	{
		$compte = new \Pv\InterfPaiement\Fedapay\CompteMarchand() ;
		$compte->CleSecrete = $this->CleSecrete ;
		$compte->CleWebhook = $this->CleWebhook ;
		return $compte ;
	}
	protected function SynchroniseCompte()
	{
		$this->_CompteMarchand->CleSecrete = $this->CleSecrete ;
		$this->_CompteMarchand->CleWebhook = $this->CleWebhook ;
	}
	protected function UrlApiEffective()
	{
		if($this->UrlApi != "")
		{
			return rtrim($this->UrlApi, '/') ;
		}
		return (strtolower($this->Environnement) == "live") ? self::URL_API_LIVE : self::URL_API_SANDBOX ;
	}
	protected function EntetesApi()
	{
		return array("Authorization: Bearer ".$this->_CompteMarchand->CleSecrete) ;
	}
	/** Objet transaction d'une réponse, enveloppé (« v1/transaction ») ou non */
	protected function ObjetTransaction($d)
	{
		if(! is_array($d))
		{
			return array() ;
		}
		foreach(array("v1/transaction", "transaction") as $cle)
		{
			if(isset($d[$cle]) && is_array($d[$cle]))
			{
				return $d[$cle] ;
			}
		}
		return $d ;
	}
	protected function EstTransmise()
	{
		return $this->_Transaction->ReferencePrestataire != "" ;
	}

	// ----- Initialisation -----

	protected function PrepareTransaction()
	{
		parent::PrepareTransaction() ;
		if($this->_EtatExecution->Id != "verification_en_cours")
		{
			return ;
		}
		$this->SynchroniseCompte() ;
		$t = $this->_Transaction ;
		$t->Montant = intval($t->Montant) ;
		$t->Monnaie = strtoupper(trim((string) $t->Monnaie)) ;
		if($t->Monnaie == "CFA" || $t->Monnaie == "")
		{
			$t->Monnaie = "XOF" ;
		}
		$t->TimestampCreation = intval(date("U")) ;
		$this->CompleteClient($t) ;
		if($this->_CompteMarchand->CleSecrete == "")
		{
			$this->DefinitEtatExec("verification_echoue", "Compte FedaPay non configuré") ;
			return ;
		}
		if($t->Montant <= 0)
		{
			$this->DefinitEtatExec("verification_echoue", "Montant invalide") ;
			return ;
		}
		$this->DefinitEtatExec("verification_ok") ;
	}
	/** @return array<string,mixed> */
	protected function DonneesCreation()
	{
		$t = $this->_Transaction ;
		$description = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $t->Designation))) ;
		$donnees = array(
			"description" => ($description != "") ? $description : "Paiement ".$t->IdTransaction,
			"amount" => intval($t->Montant),
			"currency" => array("iso" => $t->Monnaie),
			"callback_url" => $this->UrlPaiementRetour(),
			"custom_metadata" => array("id_transaction" => $t->IdTransaction, "service" => (string) $t->Cfg->NomServiceVendu),
		) ;
		if(trim($t->ClientEmail) != "")
		{
			$client = array("email" => trim($t->ClientEmail)) ;
			if(trim($t->ClientPrenom) != "") { $client["firstname"] = trim($t->ClientPrenom) ; }
			if(trim($t->ClientNom) != "") { $client["lastname"] = trim($t->ClientNom) ; }
			$tel = preg_replace('/[^0-9]/', '', (string) $t->ClientTelephone) ;
			if($tel != "")
			{
				$client["phone_number"] = array("number" => $tel, "country" => strtolower($t->ClientPaysTelephone)) ;
			}
			$donnees["customer"] = $client ;
		}
		return $donnees ;
	}
	protected function SoumetTransaction()
	{
		$this->SynchroniseCompte() ;
		$t = $this->_Transaction ;
		$client = $this->CreeClientHttp() ;
		$rep = $client->PostJson($this->UrlApiEffective()."/transactions", $this->DonneesCreation(), $this->EntetesApi()) ;
		$obj = $this->ObjetTransaction($rep->Donnees) ;
		$this->Journalise("création ".$t->IdTransaction." (".$t->Montant." ".$t->Monnaie.") : ".$this->ResumeReponse($rep, $obj)) ;
		$idFedapay = (isset($obj["id"]) && is_scalar($obj["id"])) ? (string) $obj["id"] : "" ;
		$url = "" ;
		if($rep->Aboutie() && $rep->CodeHttp < 300 && $idFedapay != "")
		{
			$t->ReferencePrestataire = $idFedapay ;
			$repJeton = $client->PostJson($this->UrlApiEffective()."/transactions/".rawurlencode($idFedapay)."/token", array(), $this->EntetesApi()) ;
			$dj = is_array($repJeton->Donnees) ? $repJeton->Donnees : array() ;
			$this->Journalise("jeton ".$t->IdTransaction." (FedaPay ".$idFedapay.") : HTTP ".$repJeton->CodeHttp.(($repJeton->Erreur != "") ? " erreur réseau : ".$repJeton->Erreur : "")) ;
			$url = (isset($dj["url"]) && is_string($dj["url"])) ? $dj["url"] : "" ;
			if($repJeton->Aboutie() && $repJeton->CodeHttp < 300 && preg_match('#^https?://#i', $url))
			{
				$t->JetonPaiement = isset($dj["token"]) ? (string) $dj["token"] : "" ;
				$this->DefinitEtatExecution("paiement_en_attente") ;
				\Pv\Misc::redirect_to($url) ;
			}
			$rep = $repJeton ;
		}
		$d = is_array($rep->Donnees) ? $rep->Donnees : array() ;
		$msg = ($rep->Erreur != "") ? "FedaPay injoignable" : $this->MessageErreurApi($d) ;
		$this->DefinitEtatExecution("paiement_echoue", "Initialisation refusée : ".(($msg != "") ? $msg : "HTTP ".$rep->CodeHttp)) ;
		$this->AfficheErreurHtml() ;
		exit ;
	}
	protected function MessageErreurApi($d)
	{
		$elts = array() ;
		foreach(array("message", "error", "errors") as $cle)
		{
			if(isset($d[$cle]))
			{
				$elts[] = is_scalar($d[$cle]) ? (string) $d[$cle] : json_encode($d[$cle]) ;
			}
		}
		return mb_substr(implode(" ", $elts), 0, 250, 'UTF-8') ;
	}

	// ----- Statut -----

	protected function InterrogeStatut()
	{
		$t = $this->_Transaction ;
		$rep = $this->CreeClientHttp()->Get($this->UrlApiEffective()."/transactions/".rawurlencode($t->ReferencePrestataire), $this->EntetesApi()) ;
		$obj = $this->ObjetTransaction($rep->Donnees) ;
		$this->Journalise("vérification ".$t->IdTransaction." (FedaPay ".$t->ReferencePrestataire.") : ".$this->ResumeReponse($rep, $obj)) ;
		if(! $rep->Aboutie() || $rep->CodeHttp >= 300 || ! isset($obj["status"]))
		{
			return null ;
		}
		$etat = strtolower((string) $obj["status"]) ;
		$s = new \Pv\InterfPaiement\StatutPasserelle() ;
		$s->Brut = $obj ;
		$s->Message = $etat ;
		$s->Montant = isset($obj["amount"]) ? intval(round(floatval($obj["amount"]))) : null ;
		if(isset($obj["currency"]) && is_array($obj["currency"]) && isset($obj["currency"]["iso"]))
		{
			$s->Devise = strtoupper((string) $obj["currency"]["iso"]) ;
		}
		if(isset($obj["custom_metadata"]) && is_array($obj["custom_metadata"]) && isset($obj["custom_metadata"]["id_transaction"]))
		{
			$s->Reference = (string) $obj["custom_metadata"]["id_transaction"] ;
		}
		$s->MoyenPaiement = (isset($obj["mode"]) && is_scalar($obj["mode"])) ? (string) $obj["mode"] : "" ;
		$s->DatePaiement = (isset($obj["approved_at"]) && is_scalar($obj["approved_at"])) ? (string) $obj["approved_at"] : "" ;
		if(in_array($etat, $this->StatutsReussis))
		{
			$s->Statut = \Pv\InterfPaiement\StatutPasserelle::REUSSI ;
			if(strpos($etat, "refunded") !== false)
			{
				$this->Journalise("transaction ".$t->IdTransaction." remboursée chez FedaPay (".$etat.")") ;
			}
		}
		elseif(in_array($etat, $this->StatutsEchoues))
		{
			$s->Statut = \Pv\InterfPaiement\StatutPasserelle::ECHOUE ;
		}
		elseif(in_array($etat, $this->StatutsAnnules))
		{
			$s->Statut = \Pv\InterfPaiement\StatutPasserelle::ANNULE ;
		}
		return $s ;
	}
	/** Résumé d'une réponse pour le journal (jamais la clé) */
	protected function ResumeReponse($rep, $obj)
	{
		if($rep->Erreur != "")
		{
			return "erreur réseau : ".$rep->Erreur ;
		}
		$elts = array("HTTP ".$rep->CodeHttp) ;
		foreach(array("id", "status", "amount", "mode") as $c)
		{
			if(isset($obj[$c]) && is_scalar($obj[$c])) { $elts[] = $c."=".$obj[$c] ; }
		}
		if($rep->CodeHttp >= 300 && is_array($rep->Donnees))
		{
			$elts[] = $this->MessageErreurApi($rep->Donnees) ;
		}
		return implode(" ", $elts) ;
	}

	// ----- Webhook -----

	protected function SignatureWebhookValide($corps)
	{
		$entete = isset($_SERVER["HTTP_X_FEDAPAY_SIGNATURE"]) ? (string) $_SERVER["HTTP_X_FEDAPAY_SIGNATURE"] : "" ;
		$horodatage = "" ;
		$signatures = array() ;
		foreach(explode(",", $entete) as $element)
		{
			$parts = explode("=", trim($element), 2) ;
			if(count($parts) != 2) { continue ; }
			if($parts[0] == "t") { $horodatage = $parts[1] ; }
			elseif($parts[0] == "s") { $signatures[] = strtolower($parts[1]) ; }
		}
		if($horodatage == "" || ! ctype_digit($horodatage) || count($signatures) == 0)
		{
			return false ;
		}
		if($this->ToleranceSignature > 0 && abs(intval(date("U")) - intval($horodatage)) > $this->ToleranceSignature)
		{
			return false ;
		}
		$attendue = hash_hmac('sha256', $horodatage.".".$corps, $this->_CompteMarchand->CleWebhook) ;
		foreach($signatures as $signature)
		{
			if(hash_equals($attendue, $signature))
			{
				return true ;
			}
		}
		return false ;
	}
	protected function TraiteNotification()
	{
		$this->SynchroniseCompte() ;
		if(! isset($_SERVER["REQUEST_METHOD"]) || strtoupper($_SERVER["REQUEST_METHOD"]) != "POST")
		{
			$this->RepondNotification(200) ;
			return ;
		}
		$corps = (string) file_get_contents("php://input") ;
		if($this->_CompteMarchand->CleWebhook != "" && ! $this->SignatureWebhookValide($corps))
		{
			$this->Journalise("webhook rejeté : signature X-FEDAPAY-SIGNATURE invalide ou périmée") ;
			$this->RepondNotification(401, "Signature invalide") ;
			return ;
		}
		$evt = json_decode($corps, true) ;
		if(! is_array($evt))
		{
			$this->RepondNotification(400, "JSON invalide") ;
			return ;
		}
		$nom = isset($evt["name"]) ? (string) $evt["name"] : (isset($evt["type"]) ? (string) $evt["type"] : "") ;
		$entite = (isset($evt["entity"]) && is_array($evt["entity"])) ? $evt["entity"] : array() ;
		$idFedapay = isset($entite["id"]) ? (string) $entite["id"] : (isset($evt["object_id"]) ? (string) $evt["object_id"] : "") ;
		if(strpos($nom, "transaction.") !== 0 || $idFedapay == "")
		{
			// Événement sans intérêt ici (client créé…) : accusé de réception
			$this->RepondNotification(200, "Ignoré") ;
			return ;
		}
		$idTransaction = $this->IdTransactionParReference($idFedapay) ;
		if($idTransaction == "")
		{
			$this->Journalise("webhook ".$nom." : transaction FedaPay ".$idFedapay." inconnue") ;
			$this->RepondNotification(200, "Inconnue") ;
			return ;
		}
		$this->TraiteNotificationTransaction($idTransaction, 200) ;
	}
}
