<?php

namespace Pv\InterfPaiement\Paypal ;

/**
 * PayPal (Orders v2), en redirection vers PayPal, entièrement côté serveur.
 *
 * Déroulement (le reste est commun, voir \Pv\InterfPaiement\Passerelle) :
 *  1. SoumetTransaction : jeton OAuth, puis POST /v2/checkout/orders (intent CAPTURE, custom_id = notre
 *     identifiant) et redirection vers le lien « payer-action » (ou « approve »). État : paiement_en_attente.
 *  2. Retour du client (return_url) : la commande approuvée est capturée par le serveur
 *     (POST /v2/checkout/orders/{id}/capture, PayPal-Request-Id pour éviter une double capture), puis relue.
 *     Retour par cancel_url : commande non approuvée = paiement annulé.
 *  3. Webhook (?resultat=notifie) : signature vérifiée par PayPal (POST /v1/notifications/verify-webhook-signature)
 *     si l'identifiant du webhook est renseigné, puis commande relue (et capturée si besoin).
 *  4. Tâche ctrlTransacts : même relecture, capture des commandes approuvées restées sans retour.
 * PayPal n'accepte pas le franc CFA : le montant est converti (TauxConversion, parité fixe XOF/EUR) ;
 * le montant de la transaction reste en devise locale pour les services vendus.
 */
class Paypal extends \Pv\InterfPaiement\Passerelle
{
	const URL_API_SANDBOX = "https://api-m.sandbox.paypal.com" ;
	const URL_API_LIVE = "https://api-m.paypal.com" ;
	public $ClientIdCompteMarchand = "" ;
	public $SecretCompteMarchand = "" ;
	/** Identifiant du webhook (tableau de bord PayPal). Vide : seule la relecture de la commande fait foi. */
	public $IdWebhookCompteMarchand = "" ;
	/** 1 : bac à sable ; 0 : production */
	public $Test = 0 ;
	public $Titre = "Paypal" ;
	public $CheminImage = "https://www.paypalobjects.com/webstatic/en_US/i/buttons/PP_logo_h_200x51.png" ;
	public $TitreSoumetFormPaiement = "Paiement par PayPal" ;
	/** Conservé pour compatibilité ; plus utilisé (tout est dans la table des transactions et le journal) */
	public $NomTableTransactPaypal = "transaction_paypal" ;
	/** Devises acceptées telles quelles par PayPal */
	public $DevisesAcceptees = array('EUR', 'USD', 'GBP', 'CAD', 'CHF', 'AUD', 'JPY') ;
	/** Conversions : devise locale => array(devise PayPal, unités locales pour 1 unité PayPal) */
	public $TauxConversion = array(
		'XOF' => array('EUR', 655.957),
		'XAF' => array('EUR', 655.957),
	) ;
	/** Nom affiché sur la page PayPal (vide : nom du compte) */
	public $NomMarque = "" ;
	public $Locale = "fr-FR" ;
	protected $JetonAcces = "" ;
	protected $ErreurCapture = "" ;

	public function EnLive()
	{
		return ($this->Test == 0) ;
	}
	public function CreeBdPaypal()
	{
		return $this->CreeBdTransaction() ;
	}
	public function NomFournisseur()
	{
		return "paypal" ;
	}
	public function LibellePrestataire()
	{
		return "PayPal" ;
	}
	protected function CreeTransaction()
	{
		return new \Pv\InterfPaiement\Paypal\Transaction() ;
	}
	protected function CreeCompteMarchand()
	{
		$compte = new \Pv\InterfPaiement\Paypal\CompteMarchand() ;
		$compte->ClientId = $this->ClientIdCompteMarchand ;
		$compte->Secret = $this->SecretCompteMarchand ;
		$compte->IdWebhook = $this->IdWebhookCompteMarchand ;
		return $compte ;
	}
	protected function SynchroniseCompte()
	{
		$this->_CompteMarchand->ClientId = $this->ClientIdCompteMarchand ;
		$this->_CompteMarchand->Secret = $this->SecretCompteMarchand ;
		$this->_CompteMarchand->IdWebhook = $this->IdWebhookCompteMarchand ;
	}
	public function UrlPaiementAnnule()
	{
		return $this->UrlRacine()."?".$this->NomParamResultat."=".urlencode($this->ValeurParamAnnule)."&idTransact=".urlencode($this->_Transaction->IdTransaction) ;
	}
	protected function UrlApiEffective()
	{
		if($this->UrlApi != "")
		{
			return rtrim($this->UrlApi, '/') ;
		}
		return $this->EnLive() ? self::URL_API_LIVE : self::URL_API_SANDBOX ;
	}
	protected function EstTransmise()
	{
		return $this->_Transaction->ReferencePrestataire != "" ;
	}

	// ----- Jeton OAuth (mis en cache jusqu'à son expiration) -----

	protected function CheminCacheJeton()
	{
		return sys_get_temp_dir()."/pv_paypal_".md5($this->UrlApiEffective()."|".$this->_CompteMarchand->ClientId).".json" ;
	}
	protected function ObtientJetonAcces($forcer=false)
	{
		if(! $forcer && $this->JetonAcces != "")
		{
			return $this->JetonAcces ;
		}
		$cache = $this->CheminCacheJeton() ;
		if(! $forcer && is_file($cache))
		{
			$c = json_decode((string) @file_get_contents($cache), true) ;
			if(is_array($c) && isset($c["jeton"], $c["expire"]) && intval($c["expire"]) > intval(date("U")) + 60)
			{
				$this->JetonAcces = (string) $c["jeton"] ;
				return $this->JetonAcces ;
			}
		}
		$rep = $this->CreeClientHttp()->PostFormulaire(
			$this->UrlApiEffective()."/v1/oauth2/token",
			array("grant_type" => "client_credentials"),
			array("Authorization: Basic ".base64_encode($this->_CompteMarchand->ClientId.":".$this->_CompteMarchand->Secret))
		) ;
		$d = is_array($rep->Donnees) ? $rep->Donnees : array() ;
		if(! $rep->Aboutie() || $rep->CodeHttp >= 300 || ! isset($d["access_token"]))
		{
			$this->Journalise("jeton OAuth refusé : ".(($rep->Erreur != "") ? "erreur réseau : ".$rep->Erreur : "HTTP ".$rep->CodeHttp.(isset($d["error"]) ? " ".$d["error"] : ""))) ;
			$this->JetonAcces = "" ;
			return "" ;
		}
		$this->JetonAcces = (string) $d["access_token"] ;
		$expire = intval(date("U")) + (isset($d["expires_in"]) ? intval($d["expires_in"]) : 3000) ;
		@file_put_contents($cache, json_encode(array("jeton" => $this->JetonAcces, "expire" => $expire)), LOCK_EX) ;
		return $this->JetonAcces ;
	}
	/**
	 * Appel authentifié ; un jeton refusé (401) est renouvelé une fois.
	 *
	 * @return \Pv\InterfPaiement\ReponseHttp
	 */
	protected function AppelleApi($methode, $chemin, $donnees=null, $entetes=array())
	{
		$rep = new \Pv\InterfPaiement\ReponseHttp() ;
		for($essai = 0 ; $essai < 2 ; $essai++)
		{
			$jeton = $this->ObtientJetonAcces($essai > 0) ;
			if($jeton == "")
			{
				$rep = new \Pv\InterfPaiement\ReponseHttp() ;
				$rep->Erreur = "jeton OAuth indisponible" ;
				return $rep ;
			}
			$tous = array_merge(array("Authorization: Bearer ".$jeton), $entetes) ;
			$client = $this->CreeClientHttp() ;
			$rep = ($methode == "GET") ? $client->Get($this->UrlApiEffective().$chemin, $tous) : $client->PostJson($this->UrlApiEffective().$chemin, $donnees, $tous) ;
			if($rep->CodeHttp != 401)
			{
				return $rep ;
			}
		}
		return $rep ;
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
		$t->Monnaie = strtoupper(trim((string) $t->Monnaie)) ;
		if($t->Monnaie == "CFA" || $t->Monnaie == "")
		{
			$t->Monnaie = "XOF" ;
		}
		$t->TimestampCreation = intval(date("U")) ;
		$this->CompleteClient($t) ;
		if($this->_CompteMarchand->ClientId == "" || $this->_CompteMarchand->Secret == "")
		{
			$this->DefinitEtatExec("verification_echoue", "Compte PayPal non configuré") ;
			return ;
		}
		if(in_array($t->Monnaie, $this->DevisesAcceptees))
		{
			$t->DevisePaiement = $t->Monnaie ;
			$t->MontantPaiement = number_format(floatval($t->Montant), 2, '.', '') ;
		}
		elseif(isset($this->TauxConversion[$t->Monnaie]) && floatval($this->TauxConversion[$t->Monnaie][1]) > 0)
		{
			$t->DevisePaiement = $this->TauxConversion[$t->Monnaie][0] ;
			$t->MontantPaiement = number_format(round(floatval($t->Montant) / floatval($this->TauxConversion[$t->Monnaie][1]), 2), 2, '.', '') ;
		}
		else
		{
			$this->DefinitEtatExec("verification_echoue", "Devise ".$t->Monnaie." non prise en charge par PayPal") ;
			return ;
		}
		if(floatval($t->MontantPaiement) < 0.01)
		{
			$this->DefinitEtatExec("verification_echoue", "Montant invalide") ;
			return ;
		}
		$this->DefinitEtatExec("verification_ok") ;
	}
	/** @return array<string,mixed> */
	protected function DonneesCommande()
	{
		$t = $this->_Transaction ;
		$description = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $t->Designation))) ;
		$contexte = array(
			"return_url" => $this->UrlPaiementRetour(),
			"cancel_url" => $this->UrlPaiementAnnule(),
			"user_action" => "PAY_NOW",
			"shipping_preference" => "NO_SHIPPING",
			"locale" => $this->Locale,
		) ;
		if($this->NomMarque != "")
		{
			$contexte["brand_name"] = mb_substr($this->NomMarque, 0, 127, 'UTF-8') ;
		}
		$paypal = array("experience_context" => $contexte) ;
		if(trim($t->ClientEmail) != "")
		{
			$paypal["email_address"] = trim($t->ClientEmail) ;
		}
		if(trim($t->ClientPrenom) != "" && trim($t->ClientNom) != "")
		{
			$paypal["name"] = array("given_name" => trim($t->ClientPrenom), "surname" => trim($t->ClientNom)) ;
		}
		return array(
			"intent" => "CAPTURE",
			"purchase_units" => array(array(
				"reference_id" => $t->IdTransaction,
				"custom_id" => $t->IdTransaction,
				"description" => mb_substr(($description != "") ? $description : "Paiement ".$t->IdTransaction, 0, 127, 'UTF-8'),
				"amount" => array("currency_code" => $t->DevisePaiement, "value" => $t->MontantPaiement),
			)),
			"payment_source" => array("paypal" => $paypal),
		) ;
	}
	protected function SoumetTransaction()
	{
		$this->SynchroniseCompte() ;
		$t = $this->_Transaction ;
		$rep = $this->AppelleApi("POST", "/v2/checkout/orders", $this->DonneesCommande(), array("PayPal-Request-Id: creation-".$t->IdTransaction)) ;
		$d = is_array($rep->Donnees) ? $rep->Donnees : array() ;
		$this->Journalise("commande ".$t->IdTransaction." (".$t->Montant." ".$t->Monnaie." = ".$t->MontantPaiement." ".$t->DevisePaiement.") : ".$this->ResumeReponse($rep, $d)) ;
		$url = $this->LienCommande($d, array("payer-action", "approve")) ;
		if($rep->Aboutie() && $rep->CodeHttp < 300 && isset($d["id"]) && $url != "")
		{
			$t->ReferencePrestataire = (string) $d["id"] ;
			$t->JetonPaiement = (string) $d["id"] ;
			$this->DefinitEtatExecution("paiement_en_attente") ;
			\Pv\Misc::redirect_to($url) ;
		}
		$msg = ($rep->Erreur != "") ? "PayPal injoignable (".$rep->Erreur.")" : $this->MessageErreurApi($d) ;
		$this->DefinitEtatExecution("paiement_echoue", "Initialisation refusée : ".(($msg != "") ? $msg : "HTTP ".$rep->CodeHttp)) ;
		$this->AfficheErreurHtml() ;
		exit ;
	}
	protected function LienCommande($d, $rels)
	{
		if(! isset($d["links"]) || ! is_array($d["links"]))
		{
			return "" ;
		}
		foreach($rels as $rel)
		{
			foreach($d["links"] as $lien)
			{
				if(is_array($lien) && isset($lien["rel"], $lien["href"]) && $lien["rel"] == $rel && preg_match('#^https?://#i', (string) $lien["href"]))
				{
					return (string) $lien["href"] ;
				}
			}
		}
		return "" ;
	}
	protected function MessageErreurApi($d)
	{
		$elts = array() ;
		foreach(array("name", "message") as $cle)
		{
			if(isset($d[$cle]) && is_scalar($d[$cle])) { $elts[] = (string) $d[$cle] ; }
		}
		if(isset($d["details"][0]["issue"])) { $elts[] = (string) $d["details"][0]["issue"] ; }
		return mb_substr(implode(" - ", $elts), 0, 250, 'UTF-8') ;
	}
	protected function ResumeReponse($rep, $d)
	{
		if($rep->Erreur != "")
		{
			return "erreur : ".$rep->Erreur ;
		}
		$elts = array("HTTP ".$rep->CodeHttp) ;
		if(isset($d["id"]) && is_scalar($d["id"])) { $elts[] = "id=".$d["id"] ; }
		if(isset($d["status"]) && is_scalar($d["status"])) { $elts[] = "status=".$d["status"] ; }
		$capture = $this->CaptureCommande($d) ;
		if($capture !== null)
		{
			$elts[] = "capture=".(isset($capture["status"]) ? $capture["status"] : "?") ;
			if(isset($capture["amount"]["value"])) { $elts[] = "montant=".$capture["amount"]["value"]." ".(isset($capture["amount"]["currency_code"]) ? $capture["amount"]["currency_code"] : "") ; }
		}
		if($rep->CodeHttp >= 300) { $elts[] = $this->MessageErreurApi($d) ; }
		return implode(" ", $elts) ;
	}

	// ----- Statut : relecture de la commande, capture si elle est approuvée -----

	/** @return array<string,mixed>|null première capture de la commande */
	protected function CaptureCommande($d)
	{
		if(isset($d["purchase_units"][0]["payments"]["captures"][0]) && is_array($d["purchase_units"][0]["payments"]["captures"][0]))
		{
			return $d["purchase_units"][0]["payments"]["captures"][0] ;
		}
		return null ;
	}
	/** @return array<string,mixed>|null */
	protected function LitCommande()
	{
		$t = $this->_Transaction ;
		$rep = $this->AppelleApi("GET", "/v2/checkout/orders/".rawurlencode($t->ReferencePrestataire)) ;
		$d = is_array($rep->Donnees) ? $rep->Donnees : array() ;
		$this->Journalise("lecture ".$t->IdTransaction." (PayPal ".$t->ReferencePrestataire.") : ".$this->ResumeReponse($rep, $d)) ;
		return ($rep->Aboutie() && $rep->CodeHttp < 300 && isset($d["status"])) ? $d : null ;
	}
	protected function CaptureApprouvee()
	{
		$t = $this->_Transaction ;
		$rep = $this->AppelleApi("POST", "/v2/checkout/orders/".rawurlencode($t->ReferencePrestataire)."/capture", array(), array("PayPal-Request-Id: capture-".$t->IdTransaction)) ;
		$d = is_array($rep->Donnees) ? $rep->Donnees : array() ;
		$this->Journalise("capture ".$t->IdTransaction." (PayPal ".$t->ReferencePrestataire.") : ".$this->ResumeReponse($rep, $d)) ;
		$this->ErreurCapture = "" ;
		if($rep->Aboutie() && $rep->CodeHttp >= 400)
		{
			$this->ErreurCapture = isset($d["details"][0]["issue"]) ? (string) $d["details"][0]["issue"] : "HTTP ".$rep->CodeHttp ;
		}
	}
	protected function InterrogeStatut()
	{
		$d = $this->LitCommande() ;
		if($d === null)
		{
			return null ;
		}
		$statutCommande = strtoupper((string) $d["status"]) ;
		if($statutCommande == "APPROVED")
		{
			// Le client a validé chez PayPal : c'est le serveur qui encaisse, puis relit la commande
			$this->CaptureApprouvee() ;
			$relue = $this->LitCommande() ;
			if($relue !== null)
			{
				$d = $relue ;
				$statutCommande = strtoupper((string) $d["status"]) ;
			}
		}
		$s = new \Pv\InterfPaiement\StatutPasserelle() ;
		$s->Brut = $d ;
		$s->Message = $statutCommande ;
		$capture = $this->CaptureCommande($d) ;
		if($statutCommande == "COMPLETED" && $capture !== null)
		{
			$etatCapture = isset($capture["status"]) ? strtoupper((string) $capture["status"]) : "" ;
			$s->Message = "commande COMPLETED, capture ".$etatCapture ;
			$s->Montant = isset($capture["amount"]["value"]) ? (string) $capture["amount"]["value"] : null ;
			$s->Devise = isset($capture["amount"]["currency_code"]) ? strtoupper((string) $capture["amount"]["currency_code"]) : "?" ;
			$s->Reference = isset($capture["custom_id"]) ? (string) $capture["custom_id"] : (isset($d["purchase_units"][0]["custom_id"]) ? (string) $d["purchase_units"][0]["custom_id"] : "") ;
			$s->DatePaiement = isset($capture["create_time"]) ? (string) $capture["create_time"] : "" ;
			$s->MoyenPaiement = (isset($d["payment_source"]) && is_array($d["payment_source"])) ? implode(",", array_keys($d["payment_source"])) : "paypal" ;
			if(in_array($etatCapture, array("COMPLETED", "REFUNDED", "PARTIALLY_REFUNDED")))
			{
				$s->Statut = \Pv\InterfPaiement\StatutPasserelle::REUSSI ;
				if($etatCapture != "COMPLETED")
				{
					$this->Journalise("transaction ".$this->_Transaction->IdTransaction." remboursée chez PayPal (".$etatCapture.")") ;
				}
			}
			elseif(in_array($etatCapture, array("DECLINED", "FAILED")))
			{
				$s->Statut = \Pv\InterfPaiement\StatutPasserelle::ECHOUE ;
			}
		}
		elseif($statutCommande == "VOIDED")
		{
			$s->Statut = \Pv\InterfPaiement\StatutPasserelle::ANNULE ;
		}
		elseif($statutCommande == "APPROVED" && $this->ErreurCapture != "" && $this->ErreurCapture != "ORDER_ALREADY_CAPTURED")
		{
			// Capture refusée (moyen de paiement refusé…) : le client doit recommencer
			$s->Message = "capture refusée : ".$this->ErreurCapture ;
			$s->Statut = \Pv\InterfPaiement\StatutPasserelle::ECHOUE ;
		}
		elseif(in_array($statutCommande, array("CREATED", "PAYER_ACTION_REQUIRED", "SAVED")) && $this->ValeurParamResultat == $this->ValeurParamAnnule)
		{
			// Retour par cancel_url sans approbation
			$s->Message = "annulé par le client" ;
			$s->Statut = \Pv\InterfPaiement\StatutPasserelle::ANNULE ;
		}
		return $s ;
	}
	/** Contrôle en devise PayPal (montant converti), au centime près */
	protected function EcartPaiement($s)
	{
		$t = $this->_Transaction ;
		if($s->Reference != "" && $s->Reference != $t->IdTransaction)
		{
			return "Référence différente : reçu ".$s->Reference.", attendu ".$t->IdTransaction ;
		}
		if($s->Montant === null || abs(floatval($s->Montant) - floatval($t->MontantPaiement)) >= 0.005)
		{
			return "Montant différent : reçu ".(($s->Montant === null) ? "?" : $s->Montant).", attendu ".$t->MontantPaiement." ".$t->DevisePaiement ;
		}
		if(strtoupper($s->Devise) != strtoupper($t->DevisePaiement))
		{
			return "Devise différente : reçu ".$s->Devise.", attendu ".$t->DevisePaiement ;
		}
		return "" ;
	}

	// ----- Webhook -----

	/** Signature contrôlée par PayPal ; l'événement est transmis tel que reçu (corps brut, non réencodé) */
	protected function SignatureWebhookValide($corps)
	{
		$entetes = array("PAYPAL-AUTH-ALGO" => "auth_algo", "PAYPAL-CERT-URL" => "cert_url", "PAYPAL-TRANSMISSION-ID" => "transmission_id",
			"PAYPAL-TRANSMISSION-SIG" => "transmission_sig", "PAYPAL-TRANSMISSION-TIME" => "transmission_time") ;
		$parties = array() ;
		foreach($entetes as $entete => $champ)
		{
			$cle = "HTTP_".str_replace("-", "_", $entete) ;
			if(! isset($_SERVER[$cle]) || $_SERVER[$cle] == "")
			{
				return false ;
			}
			$parties[] = json_encode($champ).":".json_encode((string) $_SERVER[$cle]) ;
		}
		$parties[] = '"webhook_id":'.json_encode($this->_CompteMarchand->IdWebhook) ;
		$parties[] = '"webhook_event":'.$corps ;
		$jeton = $this->ObtientJetonAcces() ;
		if($jeton == "")
		{
			return false ;
		}
		$rep = $this->CreeClientHttp()->Envoie("POST", $this->UrlApiEffective()."/v1/notifications/verify-webhook-signature", "{".implode(",", $parties)."}",
			array("Authorization: Bearer ".$jeton, "Content-Type: application/json", "Accept: application/json")) ;
		$d = is_array($rep->Donnees) ? $rep->Donnees : array() ;
		return $rep->Aboutie() && $rep->CodeHttp < 300 && isset($d["verification_status"]) && $d["verification_status"] === "SUCCESS" ;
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
		$evt = json_decode($corps, true) ;
		if(! is_array($evt))
		{
			$this->RepondNotification(400, "JSON invalide") ;
			return ;
		}
		if($this->_CompteMarchand->IdWebhook != "" && ! $this->SignatureWebhookValide($corps))
		{
			$this->Journalise("webhook rejeté : signature PayPal non vérifiée") ;
			$this->RepondNotification(401, "Signature invalide") ;
			return ;
		}
		$type = isset($evt["event_type"]) ? (string) $evt["event_type"] : "" ;
		$res = (isset($evt["resource"]) && is_array($evt["resource"])) ? $evt["resource"] : array() ;
		$idCommande = "" ;
		if(strpos($type, "CHECKOUT.ORDER.") === 0 && isset($res["id"]))
		{
			$idCommande = (string) $res["id"] ;
		}
		elseif(strpos($type, "PAYMENT.CAPTURE.") === 0 && isset($res["supplementary_data"]["related_ids"]["order_id"]))
		{
			$idCommande = (string) $res["supplementary_data"]["related_ids"]["order_id"] ;
		}
		if($idCommande == "")
		{
			$this->RepondNotification(200, "Ignoré") ;
			return ;
		}
		$idTransaction = $this->IdTransactionParReference($idCommande) ;
		if($idTransaction == "")
		{
			$this->Journalise("webhook ".$type." : commande PayPal ".$idCommande." inconnue") ;
			$this->RepondNotification(200, "Inconnue") ;
			return ;
		}
		$this->TraiteNotificationTransaction($idTransaction, 200) ;
	}
}
