<?php

namespace Pv\InterfPaiement\Hub2 ;

/**
 * Hub2 (Payment API) : Mobile Money (Orange, MTN, Moov, Wave…) avec une page de paiement sur le site.
 *
 * Tous les appels à Hub2 sont faits par le serveur (ApiKey, MerchantId, Environment) :
 *  1. SoumetTransaction : POST /payment-intents (purchaseReference = notre identifiant), puis redirection
 *     vers notre page ?etape=choix (opérateur et numéro). État : paiement_en_attente.
 *  2. ?etape=payer : POST /payment-intents/{id}/payments. Selon nextAction : formulaire du code OTP (?etape=code,
 *     POST /payment-intents/{id}/authentication), redirection (Wave, Orange en mode redirection), ou consigne
 *     USSD et page d'attente.
 *  3. Webhook (?resultat=notifie) : en-tête Hub2-Signature-V2 « t=…,v1=…,v0=… » vérifié (HMAC SHA-256 de
 *     « t.corps brut » avec le secret du webhook), puis intention relue (GET /payment-intents/{id}).
 *  4. Retour, page d'attente et tâche ctrlTransacts : intention relue (voir \Pv\InterfPaiement\Passerelle).
 * Les étapes du formulaire ne sont accessibles qu'à la session qui a lancé le paiement.
 */
class Hub2 extends \Pv\InterfPaiement\Passerelle
{
	const URL_API = "https://api.hub2.io" ;
	public $ApiKeyCompteMarchand = "" ;
	public $MerchantIdCompteMarchand = "" ;
	/** Secret du webhook (whsec_…). Vide : seule la relecture de l'intention fait foi. */
	public $SecretWebhookCompteMarchand = "" ;
	/** "sandbox" ou "live" (en-tête Environment, doit correspondre à la clé) */
	public $Environnement = "sandbox" ;
	public $Pays = "CI" ;
	/** Opérateurs proposés : valeur « provider » de Hub2 => libellé */
	public $Fournisseurs = array("orange" => "Orange Money", "mtn" => "MTN MoMo", "moov" => "Moov Money", "wave" => "Wave") ;
	/** Opérateurs qui renvoient le client vers leur page (URL de retour transmises) */
	public $FournisseursRedirection = array("wave") ;
	/** Nom commercial affiché par l'opérateur (overrideBusinessName, obligatoire pour les agrégateurs) */
	public $NomEntreprise = "" ;
	/** Écart maximal (secondes) entre l'horodatage signé du webhook et l'heure du serveur ; 0 : pas de contrôle */
	public $ToleranceSignature = 300 ;
	/** Durée de validité du jeton d'une intention chez Hub2 (secondes) */
	public $DureeJeton = 1800 ;
	public $Titre = "Hub2" ;
	public $TitreSoumetFormPaiement = "Paiement Mobile Money" ;

	public function NomFournisseur()
	{
		return "hub2" ;
	}
	public function LibellePrestataire()
	{
		return "Hub2" ;
	}
	protected function CreeTransaction()
	{
		return new \Pv\InterfPaiement\Hub2\Transaction() ;
	}
	protected function CreeCompteMarchand()
	{
		$compte = new \Pv\InterfPaiement\Hub2\CompteMarchand() ;
		$this->RecopieCompte($compte) ;
		return $compte ;
	}
	protected function RecopieCompte($compte)
	{
		$compte->ApiKey = $this->ApiKeyCompteMarchand ;
		$compte->MerchantId = $this->MerchantIdCompteMarchand ;
		$compte->SecretWebhook = $this->SecretWebhookCompteMarchand ;
	}
	protected function SynchroniseCompte()
	{
		$this->RecopieCompte($this->_CompteMarchand) ;
	}
	protected function UrlApiEffective()
	{
		return ($this->UrlApi != "") ? rtrim($this->UrlApi, '/') : self::URL_API ;
	}
	protected function EntetesApi()
	{
		return array(
			"ApiKey: ".$this->_CompteMarchand->ApiKey,
			"MerchantId: ".$this->_CompteMarchand->MerchantId,
			"Environment: ".((strtolower($this->Environnement) == "live") ? "live" : "sandbox"),
		) ;
	}
	public function UrlEtape($etape)
	{
		return $this->UrlRacine()."?etape=".urlencode($etape)."&idTransact=".urlencode($this->_Transaction->IdTransaction) ;
	}
	protected function EstTransmise()
	{
		return $this->_Transaction->ReferencePrestataire != "" ;
	}
	public function MessageAttente()
	{
		return (string) $this->_Transaction->MessageAction ;
	}
	protected function CleSession($idTransaction)
	{
		return "pv_hub2_".$this->NomElementApplication."_".$idTransaction ;
	}
	protected function JetonValide()
	{
		return $this->_Transaction->JetonPaiement != "" && intval(date("U")) < intval($this->_Transaction->TimestampCreation) + $this->DureeJeton - 60 ;
	}
	/** Numéro sans indicatif ni séparateurs */
	protected function NormaliseNumero($numero)
	{
		$numero = preg_replace('/[^0-9]/', '', (string) $numero) ;
		if(strlen($numero) > 10 && strpos($numero, "225") === 0)
		{
			$numero = substr($numero, 3) ;
		}
		return $numero ;
	}

	// ----- 1. Intention de paiement -----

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
		if($this->_CompteMarchand->ApiKey == "" || $this->_CompteMarchand->MerchantId == "")
		{
			$this->DefinitEtatExec("verification_echoue", "Compte Hub2 non configuré") ;
			return ;
		}
		if($t->Montant <= 0)
		{
			$this->DefinitEtatExec("verification_echoue", "Montant invalide") ;
			return ;
		}
		$this->DefinitEtatExec("verification_ok") ;
	}
	protected function SoumetTransaction()
	{
		$this->SynchroniseCompte() ;
		$t = $this->_Transaction ;
		$donnees = array(
			"customerReference" => ($t->ReferenceClient != "") ? $t->ReferenceClient : "client-".$t->IdTransaction,
			"purchaseReference" => $t->IdTransaction,
			"amount" => intval($t->Montant),
			"currency" => $t->Monnaie,
		) ;
		if($this->NomEntreprise != "")
		{
			$donnees["overrideBusinessName"] = $this->NomEntreprise ;
		}
		$rep = $this->CreeClientHttp()->PostJson($this->UrlApiEffective()."/payment-intents", $donnees, $this->EntetesApi()) ;
		$d = is_array($rep->Donnees) ? $rep->Donnees : array() ;
		$this->Journalise("intention ".$t->IdTransaction." (".$t->Montant." ".$t->Monnaie.") : ".$this->ResumeReponse($rep, $d)) ;
		if($rep->Aboutie() && $rep->CodeHttp < 300 && isset($d["id"], $d["token"]))
		{
			$t->ReferencePrestataire = (string) $d["id"] ;
			$t->JetonPaiement = (string) $d["token"] ;
			$t->TimestampCreation = intval(date("U")) ;
			$this->DefinitEtatExecution("paiement_en_attente") ;
			$_SESSION[$this->CleSession($t->IdTransaction)] = 1 ;
			\Pv\Misc::redirect_to($this->UrlEtape("choix")) ;
		}
		$msg = ($rep->Erreur != "") ? "Hub2 injoignable (".$rep->Erreur.")" : $this->MessageErreurApi($d) ;
		$this->DefinitEtatExecution("paiement_echoue", "Initialisation refusée : ".(($msg != "") ? $msg : "HTTP ".$rep->CodeHttp)) ;
		$this->AfficheErreurHtml() ;
		exit ;
	}

	// ----- 2. Étapes de la page de paiement -----

	public function Execute()
	{
		$etape = \Pv\Misc::_GET_def("etape") ;
		if(in_array($etape, array("choix", "payer", "code"), true))
		{
			if(session_status() != PHP_SESSION_ACTIVE)
			{
				session_start() ;
			}
			$this->ExecuteEtape($etape) ;
			return ;
		}
		parent::Execute() ;
	}
	protected function ExecuteEtape($etape)
	{
		$this->SynchroniseCompte() ;
		$id = \Pv\Misc::_GET_def("idTransact") ;
		if($id == "" || empty($_SESSION[$this->CleSession($id)]))
		{
			$this->_EtatExecution->Id = "transaction_invalide" ;
			$this->AfficheErreurHtml() ;
			exit ;
		}
		$this->Verrouille($id) ;
		if(! $this->ChargeTransaction($id))
		{
			$this->_EtatExecution->Id = "transaction_invalide" ;
			$this->AfficheErreurHtml() ;
			exit ;
		}
		if(in_array($this->_EtatExecution->Id, $this->EtatsFinals) || $this->EtatAcquis())
		{
			\Pv\Misc::redirect_to($this->UrlPaiementRetour()) ;
		}
		if(! $this->JetonValide())
		{
			$this->DefinitEtatExecution("paiement_expire", "Délai de paiement dépassé (jeton Hub2 expiré)") ;
			\Pv\Misc::redirect_to($this->UrlPaiementRetour()) ;
		}
		$t = $this->_Transaction ;
		if($etape == "choix")
		{
			echo $this->CtnFormulaireChoix("") ;
			exit ;
		}
		if($etape == "payer")
		{
			if(strtoupper($_SERVER["REQUEST_METHOD"]) != "POST")
			{
				\Pv\Misc::redirect_to($this->UrlEtape("choix")) ;
			}
			$fournisseur = \Pv\Misc::_POST_def("fournisseur") ;
			$numero = $this->NormaliseNumero(\Pv\Misc::_POST_def("numero")) ;
			$t->Fournisseur = isset($this->Fournisseurs[$fournisseur]) ? $fournisseur : "" ;
			$t->Numero = $numero ;
			if($t->Fournisseur == "" || strlen($numero) < 8 || strlen($numero) > 12)
			{
				echo $this->CtnFormulaireChoix(($t->Fournisseur == "") ? "Choisissez votre opérateur." : "Saisissez un numéro de téléphone valide (10 chiffres).") ;
				exit ;
			}
			$mobile = array("msisdn" => $numero) ;
			if(in_array($fournisseur, $this->FournisseursRedirection))
			{
				$mobile["onSuccessRedirectionUrl"] = $this->UrlPaiementRetour() ;
				$mobile["onFailedRedirectionUrl"] = $this->UrlPaiementRetour() ;
			}
			$rep = $this->CreeClientHttp()->PostJson(
				$this->UrlApiEffective()."/payment-intents/".rawurlencode($t->ReferencePrestataire)."/payments",
				array("token" => $t->JetonPaiement, "paymentMethod" => "mobile_money", "country" => $this->Pays, "provider" => $fournisseur, "mobileMoney" => $mobile),
				$this->EntetesApi()
			) ;
			$this->Journalise("tentative ".$t->IdTransaction." (".$fournisseur.") : ".$this->ResumeReponse($rep, is_array($rep->Donnees) ? $rep->Donnees : array())) ;
			$this->TraiteReponseTentative($rep, "choix") ;
			return ;
		}
		// Code OTP
		if(strtoupper($_SERVER["REQUEST_METHOD"]) != "POST")
		{
			echo $this->CtnFormulaireCode($t->MessageAction, "") ;
			exit ;
		}
		$code = preg_replace('/[^0-9A-Za-z]/', '', (string) \Pv\Misc::_POST_def("code")) ;
		if($code == "" || strlen($code) > 12)
		{
			echo $this->CtnFormulaireCode($t->MessageAction, "Saisissez le code reçu.") ;
			exit ;
		}
		$rep = $this->CreeClientHttp()->PostJson(
			$this->UrlApiEffective()."/payment-intents/".rawurlencode($t->ReferencePrestataire)."/authentication",
			array("token" => $t->JetonPaiement, "confirmationCode" => $code),
			$this->EntetesApi()
		) ;
		$this->Journalise("code ".$t->IdTransaction." : ".$this->ResumeReponse($rep, is_array($rep->Donnees) ? $rep->Donnees : array())) ;
		$this->TraiteReponseTentative($rep, "code") ;
	}
	/** Action demandée au client : celle de l'intention, sinon celle de la dernière tentative */
	protected function ActionSuivante($d)
	{
		if(isset($d["nextAction"]["type"]) && is_array($d["nextAction"]))
		{
			return $d["nextAction"] ;
		}
		if(isset($d["payments"]) && is_array($d["payments"]) && count($d["payments"]) > 0)
		{
			$dernier = end($d["payments"]) ;
			if(is_array($dernier) && isset($dernier["nextAction"]["type"]))
			{
				return $dernier["nextAction"] ;
			}
		}
		return null ;
	}
	protected function TraiteReponseTentative($rep, $etapeErreur)
	{
		$t = $this->_Transaction ;
		$d = is_array($rep->Donnees) ? $rep->Donnees : array() ;
		if(! $rep->Aboutie() || $rep->CodeHttp >= 300)
		{
			if($rep->CodeHttp == 401)
			{
				$this->DefinitEtatExecution("paiement_expire", "Délai de paiement dépassé (".$this->MessageErreurApi($d).")") ;
				\Pv\Misc::redirect_to($this->UrlPaiementRetour()) ;
			}
			$msg = ($rep->Erreur != "") ? "Le service de paiement ne répond pas, réessayez dans un instant." : $this->MessageClient($d) ;
			echo ($etapeErreur == "code") ? $this->CtnFormulaireCode($t->MessageAction, $msg) : $this->CtnFormulaireChoix($msg) ;
			exit ;
		}
		if(isset($d["status"]) && $d["status"] == "payment_required" && isset($d["lastPaymentFailure"]))
		{
			// Tentative refusée tout de suite (solde, code incorrect…) : le client peut réessayer
			$t->MessageAction = "" ;
			$motif = (isset($d["lastPaymentFailure"]["message"]) && is_scalar($d["lastPaymentFailure"]["message"])) ? (string) $d["lastPaymentFailure"]["message"] : "" ;
			$this->DefinitEtatExecution("paiement_en_attente", "Tentative refusée : ".(isset($d["lastPaymentFailure"]["code"]) ? $d["lastPaymentFailure"]["code"] : "?")) ;
			echo $this->CtnFormulaireChoix("Le paiement n'a pas abouti".(($motif != "") ? " : ".$motif : ".")." Vous pouvez réessayer.") ;
			exit ;
		}
		$action = $this->ActionSuivante($d) ;
		$t->MessageAction = ($action !== null && isset($action["message"])) ? (string) $action["message"] : "" ;
		$this->DefinitEtatExecution("paiement_en_attente") ;
		if($action !== null && $action["type"] == "otp")
		{
			echo $this->CtnFormulaireCode($t->MessageAction, "") ;
			exit ;
		}
		if($action !== null && $action["type"] == "redirection" && isset($action["data"]["url"]) && preg_match('#^https?://#i', (string) $action["data"]["url"]))
		{
			$methode = isset($action["data"]["method"]) ? strtolower((string) $action["data"]["method"]) : "get" ;
			$champs = (isset($action["data"]["data"]) && is_array($action["data"]["data"])) ? $action["data"]["data"] : array() ;
			if($methode == "post")
			{
				echo $this->CtnRedirectionPost((string) $action["data"]["url"], $champs) ;
				exit ;
			}
			$url = (string) $action["data"]["url"] ;
			if(count($champs) > 0)
			{
				$url .= ((strpos($url, "?") === false) ? "?" : "&").http_build_query($champs) ;
			}
			\Pv\Misc::redirect_to($url) ;
		}
		// USSD ou traitement en cours : page d'attente (la consigne y est rappelée)
		\Pv\Misc::redirect_to($this->UrlPaiementRetour()) ;
	}
	/** Message d'erreur compréhensible par le client */
	protected function MessageClient($d)
	{
		$code = isset($d["code"]) ? (string) $d["code"] : "" ;
		$messages = array(
			"invalid_sandbox_msisdn" => "Numéro de test non reconnu.",
			"msisdn_invalid" => "Numéro de téléphone invalide pour cet opérateur.",
			"invalid_msisdn" => "Numéro de téléphone invalide pour cet opérateur.",
			"provider_not_allowed" => "Cet opérateur n'est pas disponible pour le moment.",
			"wrong_provider" => "Cet opérateur n'est pas disponible pour le moment.",
		) ;
		if(isset($messages[$code]))
		{
			return $messages[$code] ;
		}
		return "Le paiement n'a pas pu être lancé. Vérifiez votre numéro ou choisissez un autre opérateur." ;
	}
	protected function MessageErreurApi($d)
	{
		$elts = array() ;
		foreach(array("code", "message", "statusCode") as $cle)
		{
			if(isset($d[$cle]) && is_scalar($d[$cle])) { $elts[] = (string) $d[$cle] ; }
			elseif(isset($d[$cle]) && is_array($d[$cle])) { $elts[] = json_encode($d[$cle]) ; }
		}
		return mb_substr(implode(" - ", $elts), 0, 250, 'UTF-8') ;
	}
	protected function ResumeReponse($rep, $d)
	{
		if($rep->Erreur != "")
		{
			return "erreur réseau : ".$rep->Erreur ;
		}
		$elts = array("HTTP ".$rep->CodeHttp) ;
		foreach(array("id", "status", "amount", "currency") as $c)
		{
			if(isset($d[$c]) && is_scalar($d[$c])) { $elts[] = $c."=".$d[$c] ; }
		}
		$action = $this->ActionSuivante($d) ;
		if($action !== null) { $elts[] = "action=".$action["type"] ; }
		if(isset($d["lastPaymentFailure"]["code"])) { $elts[] = "echec=".$d["lastPaymentFailure"]["code"] ; }
		if($rep->CodeHttp >= 300) { $elts[] = $this->MessageErreurApi($d) ; }
		return implode(" ", $elts) ;
	}

	// ----- Pages (à habiller par l'application) -----

	protected function CtnFormulaireChoix($erreur)
	{
		$t = $this->_Transaction ;
		$options = '' ;
		foreach($this->Fournisseurs as $valeur => $libelle)
		{
			$options .= '<label><input type="radio" name="fournisseur" value="'.htmlspecialchars($valeur).'"'.(($t->Fournisseur == $valeur) ? ' checked' : '').'> '.htmlspecialchars($libelle).'</label><br>' ;
		}
		return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>'.htmlspecialchars($this->TitreSoumetFormPaiement).'</title></head><body>
<h3>'.htmlspecialchars($this->TitreSoumetFormPaiement).' : '.intval($t->Montant).' '.htmlspecialchars($t->Monnaie).'</h3>
'.(($erreur != "") ? '<p style="color:red">'.htmlspecialchars($erreur).'</p>' : '').'
<form method="post" action="'.htmlspecialchars($this->UrlEtape("payer")).'">'.$options.'
<input type="tel" name="numero" value="'.htmlspecialchars($t->Numero).'" required> <button type="submit">Payer</button></form>
</body></html>' ;
	}
	protected function CtnFormulaireCode($message, $erreur)
	{
		return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>'.htmlspecialchars($this->TitreSoumetFormPaiement).'</title></head><body>
<h3>Code de confirmation</h3>
'.(($message != "") ? '<p>'.htmlspecialchars($message).'</p>' : '').(($erreur != "") ? '<p style="color:red">'.htmlspecialchars($erreur).'</p>' : '').'
<form method="post" action="'.htmlspecialchars($this->UrlEtape("code")).'"><input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" required> <button type="submit">Valider</button></form>
</body></html>' ;
	}
	protected function CtnRedirectionPost($url, $champs)
	{
		$entrees = '' ;
		foreach($champs as $nom => $valeur)
		{
			$entrees .= '<input type="hidden" name="'.htmlspecialchars((string) $nom).'" value="'.htmlspecialchars(is_scalar($valeur) ? (string) $valeur : json_encode($valeur)).'">' ;
		}
		return '<!doctype html><html><head><meta charset="utf-8"></head><body onload="document.forms[0].submit()">
<form method="post" action="'.htmlspecialchars($url).'">'.$entrees.'<noscript><button type="submit">Continuer</button></noscript></form></body></html>' ;
	}

	// ----- 3. Statut -----

	protected function InterrogeStatut()
	{
		$t = $this->_Transaction ;
		$rep = $this->CreeClientHttp()->Get($this->UrlApiEffective()."/payment-intents/".rawurlencode($t->ReferencePrestataire), $this->EntetesApi()) ;
		$d = is_array($rep->Donnees) ? $rep->Donnees : array() ;
		$this->Journalise("vérification ".$t->IdTransaction." (Hub2 ".$t->ReferencePrestataire.") : ".$this->ResumeReponse($rep, $d)) ;
		if(! $rep->Aboutie() || $rep->CodeHttp >= 300 || ! isset($d["status"]))
		{
			return null ;
		}
		$etat = strtolower((string) $d["status"]) ;
		$s = new \Pv\InterfPaiement\StatutPasserelle() ;
		$s->Brut = $d ;
		$s->Message = $etat.((isset($d["lastPaymentFailure"]["message"]) && is_scalar($d["lastPaymentFailure"]["message"])) ? " - ".$d["lastPaymentFailure"]["message"] : "") ;
		$s->Montant = isset($d["amount"]) ? intval(round(floatval($d["amount"]))) : null ;
		$s->Devise = isset($d["currency"]) ? strtoupper((string) $d["currency"]) : "?" ;
		$s->Reference = isset($d["purchaseReference"]) ? (string) $d["purchaseReference"] : "" ;
		if(isset($d["payments"]) && is_array($d["payments"]) && count($d["payments"]) > 0)
		{
			$dernier = end($d["payments"]) ;
			if(is_array($dernier) && isset($dernier["provider"])) { $s->MoyenPaiement = (string) $dernier["provider"] ; }
		}
		if($etat == "successful")
		{
			$s->Statut = \Pv\InterfPaiement\StatutPasserelle::REUSSI ;
		}
		elseif($etat == "failed")
		{
			$s->Statut = \Pv\InterfPaiement\StatutPasserelle::ECHOUE ;
		}
		elseif($etat == "canceled")
		{
			$s->Statut = \Pv\InterfPaiement\StatutPasserelle::ANNULE ;
		}
		elseif($etat == "payment_required" && intval(date("U")) > intval($t->TimestampCreation) + $this->DureeJeton + 900)
		{
			// Plus aucune tentative possible avec ce jeton
			$s->Message = "délai de paiement dépassé".((isset($d["lastPaymentFailure"]["message"])) ? " - ".$d["lastPaymentFailure"]["message"] : "") ;
			$s->Statut = isset($d["lastPaymentFailure"]) ? \Pv\InterfPaiement\StatutPasserelle::ECHOUE : \Pv\InterfPaiement\StatutPasserelle::ANNULE ;
		}
		return $s ;
	}
	/**
	 * Page d'attente : si la tentative a échoué et que le client peut réessayer (même session, jeton valide),
	 * on lui repropose le formulaire avec le motif ; si Hub2 attend un code, le formulaire du code.
	 */
	protected function ConfirmeTransactionEnAttente()
	{
		$t = $this->_Transaction ;
		$d = ($this->DerniereVerif !== null) ? $this->DerniereVerif->Brut : array() ;
		$proprietaire = ! empty($_SESSION[$this->CleSession($t->IdTransaction)]) ;
		if($proprietaire && $this->JetonValide() && isset($d["status"]))
		{
			if($d["status"] == "payment_required" && isset($d["lastPaymentFailure"]))
			{
				$t->MessageAction = "" ;
				$this->DefinitEtatExecution("paiement_en_attente", $this->DerniereVerif->Message) ;
				$motif = (isset($d["lastPaymentFailure"]["message"]) && is_scalar($d["lastPaymentFailure"]["message"])) ? (string) $d["lastPaymentFailure"]["message"] : "" ;
				echo $this->CtnFormulaireChoix("Le paiement n'a pas abouti".(($motif != "") ? " : ".$motif : ".")." Vous pouvez réessayer.") ;
				return ;
			}
			$action = $this->ActionSuivante($d) ;
			if($d["status"] == "action_required" && $action !== null && $action["type"] == "otp")
			{
				echo $this->CtnFormulaireCode(isset($action["message"]) ? (string) $action["message"] : $t->MessageAction, "") ;
				return ;
			}
		}
		parent::ConfirmeTransactionEnAttente() ;
	}

	// ----- 4. Webhook -----

	protected function SignatureWebhookValide($corps)
	{
		$entete = isset($_SERVER["HTTP_HUB2_SIGNATURE_V2"]) ? (string) $_SERVER["HTTP_HUB2_SIGNATURE_V2"] : "" ;
		$horodatage = "" ;
		$signatures = array() ;
		foreach(explode(",", $entete) as $element)
		{
			$parts = explode("=", trim($element), 2) ;
			if(count($parts) != 2) { continue ; }
			if($parts[0] == "t") { $horodatage = $parts[1] ; }
			elseif($parts[0] == "v1" || $parts[0] == "v0") { $signatures[] = strtolower($parts[1]) ; }
		}
		if($horodatage == "" || ! ctype_digit($horodatage) || count($signatures) == 0)
		{
			return false ;
		}
		if($this->ToleranceSignature > 0 && abs(intval(date("U")) - intval($horodatage)) > $this->ToleranceSignature)
		{
			return false ;
		}
		$attendue = hash_hmac('sha256', $horodatage.".".$corps, $this->_CompteMarchand->SecretWebhook) ;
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
		if($this->_CompteMarchand->SecretWebhook != "" && ! $this->SignatureWebhookValide($corps))
		{
			$this->Journalise("webhook rejeté : signature Hub2-Signature-V2 invalide ou périmée") ;
			$this->RepondNotification(401, "Signature invalide") ;
			return ;
		}
		$evt = json_decode($corps, true) ;
		if(! is_array($evt))
		{
			$this->RepondNotification(400, "JSON invalide") ;
			return ;
		}
		$type = isset($evt["type"]) ? (string) $evt["type"] : "" ;
		$data = (isset($evt["data"]) && is_array($evt["data"])) ? $evt["data"] : array() ;
		$idIntention = "" ;
		if(strpos($type, "payment_intent.") === 0 && isset($data["id"]))
		{
			$idIntention = (string) $data["id"] ;
		}
		elseif(strpos($type, "payment.") === 0 && isset($data["intentId"]))
		{
			$idIntention = (string) $data["intentId"] ;
		}
		if($idIntention == "")
		{
			$this->RepondNotification(200, "Ignoré") ;
			return ;
		}
		$idTransaction = $this->IdTransactionParReference($idIntention) ;
		if($idTransaction == "")
		{
			$this->Journalise("webhook ".$type." : intention Hub2 ".$idIntention." inconnue") ;
			$this->RepondNotification(200, "Inconnue") ;
			return ;
		}
		$this->TraiteNotificationTransaction($idTransaction, 200) ;
	}
}
