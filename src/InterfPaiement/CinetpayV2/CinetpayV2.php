<?php

namespace Pv\InterfPaiement\CinetpayV2 ;

/**
 * CinetPay (API Checkout v2), en redirection vers le guichet CinetPay.
 *
 * Déroulement :
 *  1. SoumetTransaction : initialisation côté serveur (POST {UrlApi}/payment, clé API jamais envoyée au navigateur),
 *     puis redirection vers la page de paiement CinetPay (payment_url). État : paiement_en_attente.
 *  2. Notification serveur à serveur (?resultat=notifie) : x-token vérifié (HMAC SHA-256, clé secrète) si la clé
 *     secrète est renseignée, puis statut demandé à CinetPay (POST {UrlApi}/payment/check). Réponse 200.
 *  3. Retour du client (?resultat=paiement_termine) : statut demandé à CinetPay ; page d'attente tant qu'il
 *     n'est pas tranché. Le contenu posté par le navigateur n'est jamais pris pour preuve de paiement.
 *  4. Tâche ctrlTransacts : vérifie les paiements restés en attente, expire ceux sans réponse.
 * Un paiement n'est réussi que si CinetPay renvoie ACCEPTED avec le montant et la devise attendus.
 */
class CinetpayV2 extends \Pv\InterfPaiement\InterfPaiement
{
	public $ApiKeyCompteMarchand = "" ;
	public $SiteIdCompteMarchand = "" ;
	/** Clé secrète (contrôle du x-token des notifications). Vide : seule la vérification de statut fait foi. */
	public $SecretKeyCompteMarchand = "" ;
	/** ALL, MOBILE_MONEY, CREDIT_CARD, WALLET */
	public $ChannelsTransaction = "ALL" ;
	public $Titre = "Cinetpay" ;
	public $TitreSoumetFormPaiement = "Paiement par CinetPay" ;
	public $MsgSoumetFormPaiement  = "Paiement en cours, veuillez patienter..." ;
	public $CheminImage = "https://cinetpay.com/images/logo.png" ;
	/** Table de suivi détaillé des échanges (facultative : vide pour ne rien y écrire) */
	public $NomTableTransactCinetpay = "transaction_cinetpay2" ;
	/** Adresse de l'API (modifiable pour un serveur de test) */
	public $UrlApi = "https://api-checkout.cinetpay.com/v2" ;
	/** Délai des appels à l'API, en secondes */
	public $DelaiHttp = 20 ;
	/** Au-delà (heures), un paiement toujours en attente chez CinetPay est expiré */
	public $DelaiExpirTransact = 24 ;
	/** Au-delà (heures), une transaction jamais transmise à CinetPay est expirée */
	public $DelaiExpirNonSoumise = 1 ;
	/** Page d'attente au retour du client : rafraîchissement (secondes) et nombre d'essais */
	public $IntervalleAttente = 5 ;
	public $MaxEssaisAttente = 24 ;
	/** Champs de la notification concaténés, dans cet ordre, pour le x-token */
	public $ChampsSignature = array(
		'cpm_site_id', 'cpm_trans_id', 'cpm_trans_date', 'cpm_amount', 'cpm_currency', 'signature',
		'payment_method', 'cel_phone_num', 'cpm_phone_prefixe', 'cpm_language', 'cpm_version',
		'cpm_payment_config', 'cpm_page_action', 'cpm_custom', 'cpm_designation', 'cpm_error_message',
	) ;
	/** Devises sans décimales, dont le montant doit être un multiple de 5 */
	public $DevisesMultiple5 = array('XOF', 'XAF') ;
	protected $FichVerrou = null ;
	protected $CheminVerrou = "" ;
	/** @var array<string,mixed>|null dernière réponse de vérification */
	protected $DerniereVerif = null ;
	public function CreeBdCinetpay()
	{
		return $this->CreeBdTransaction() ;
	}
	public function UrlPaiementNotif()
	{
		return $this->UrlRacine()."?".$this->NomParamResultat."=".urlencode($this->ValeurParamNotifie) ;
	}
	public function UrlPaiementRetour()
	{
		return $this->UrlRacine()."?".$this->NomParamResultat."=".urlencode($this->ValeurParamTermine)."&idTransact=".urlencode($this->_Transaction->IdTransaction) ;
	}
	public function NomFournisseur()
	{
		return "cinetpay_v2" ;
	}
	protected function CreeTransaction()
	{
		$transact = new \Pv\InterfPaiement\CinetpayV2\Transaction() ;
		$transact->Channels = ($this->ChannelsTransaction != "") ? $this->ChannelsTransaction : "ALL" ;
		return $transact ;
	}
	protected function CreeCompteMarchand()
	{
		$compte = new \Pv\InterfPaiement\CinetpayV2\CompteMarchand() ;
		$compte->ApiKey = $this->ApiKeyCompteMarchand ;
		$compte->SiteId = $this->SiteIdCompteMarchand ;
		$compte->SecretKey = $this->SecretKeyCompteMarchand ;
		return $compte ;
	}
	/** Les identifiants peuvent être renseignés après la construction (configuration de l'application) */
	protected function SynchroniseCompte()
	{
		$this->_CompteMarchand->ApiKey = $this->ApiKeyCompteMarchand ;
		$this->_CompteMarchand->SiteId = $this->SiteIdCompteMarchand ;
		$this->_CompteMarchand->SecretKey = $this->SecretKeyCompteMarchand ;
	}
	protected function CreeClientHttp()
	{
		$client = new \Pv\InterfPaiement\ClientHttp() ;
		$client->Delai = $this->DelaiHttp ;
		return $client ;
	}
	/**
	 * Coordonnées du client (nom, e-mail, téléphone…) : à compléter par l'application.
	 * Requises par CinetPay pour le paiement par carte.
	 */
	protected function CompleteClient(& $transaction)
	{
	}

	// ----- 1. Initialisation -----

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
		if($t->Channels == "")
		{
			$t->Channels = "ALL" ;
		}
		$t->TimestampCreation = intval(date("U")) ;
		$this->CompleteClient($t) ;
		if($this->_CompteMarchand->ApiKey == "" || $this->_CompteMarchand->SiteId == "")
		{
			$this->DefinitEtatExec("verification_echoue", "Compte marchand CinetPay non configuré") ;
			return ;
		}
		if($t->Montant <= 0)
		{
			$this->DefinitEtatExec("verification_echoue", "Montant invalide") ;
			return ;
		}
		if(in_array($t->Monnaie, $this->DevisesMultiple5) && $t->Montant % 5 != 0)
		{
			$this->DefinitEtatExec("verification_echoue", "Le montant doit être un multiple de 5 ".$t->Monnaie) ;
			return ;
		}
		$this->DefinitEtatExec("verification_ok") ;
	}
	/** Description acceptée par CinetPay : sans caractères spéciaux, longueur bornée */
	protected function DescriptionCinetpay($texte)
	{
		$texte = preg_replace('/[#$\/_&<>"\'\\\\%*{}\[\]|^~`]+/u', ' ', (string) $texte) ;
		$texte = trim(preg_replace('/\s+/u', ' ', $texte)) ;
		if(function_exists('mb_substr'))
		{
			$texte = mb_substr($texte, 0, 100, 'UTF-8') ;
		}
		return ($texte != "") ? $texte : "Paiement ".$this->_Transaction->IdTransaction ;
	}
	/** @return array<string,mixed> */
	protected function DonneesInitialisation()
	{
		$t = $this->_Transaction ;
		$donnees = array(
			"apikey" => $this->_CompteMarchand->ApiKey,
			"site_id" => $this->_CompteMarchand->SiteId,
			"transaction_id" => $t->IdTransaction,
			"amount" => intval($t->Montant),
			"currency" => $t->Monnaie,
			"description" => $this->DescriptionCinetpay($t->Designation),
			"notify_url" => $this->UrlPaiementNotif(),
			"return_url" => $this->UrlPaiementRetour(),
			"channels" => $t->Channels,
			"lang" => ($this->_CompteMarchand->Langage != "") ? $this->_CompteMarchand->Langage : "fr",
			"metadata" => (string) $t->Cfg->NomServiceVendu,
		) ;
		$clients = array(
			"customer_id" => $t->CustomerId, "customer_name" => $t->CustomerName, "customer_surname" => $t->CustomerSurname,
			"customer_email" => $t->CustomerEmail, "customer_phone_number" => $t->CustomerPhoneNumber,
			"customer_address" => $t->CustomerAddress, "customer_city" => $t->CustomerCity,
			"customer_country" => $t->CustomerCountry, "customer_state" => $t->CustomerState, "customer_zip_code" => $t->CustomerZipCode,
		) ;
		foreach($clients as $nom => $valeur)
		{
			if(trim((string) $valeur) != "")
			{
				$donnees[$nom] = trim((string) $valeur) ;
			}
		}
		return $donnees ;
	}
	protected function SoumetTransaction()
	{
		$this->SynchroniseCompte() ;
		$t = $this->_Transaction ;
		$donnees = $this->DonneesInitialisation() ;
		$rep = $this->CreeClientHttp()->PostJson($this->UrlApi."/payment", $donnees) ;
		$d = is_array($rep->Donnees) ? $rep->Donnees : array() ;
		$this->Journalise("initialisation ".$t->IdTransaction." (".$t->Montant." ".$t->Monnaie.") : ".$this->ResumeReponse($rep)) ;
		$url = (isset($d["data"]) && is_array($d["data"]) && isset($d["data"]["payment_url"])) ? (string) $d["data"]["payment_url"] : "" ;
		if($rep->Aboutie() && isset($d["code"]) && strval($d["code"]) == "201" && preg_match('#^https?://#i', $url))
		{
			$t->JetonPaiement = isset($d["data"]["payment_token"]) ? (string) $d["data"]["payment_token"] : "" ;
			$this->DefinitEtatExecution("paiement_en_attente") ;
			$this->SuitTransactCinetpay("initialisation", $donnees, $d) ;
			\Pv\Misc::redirect_to($url) ;
		}
		$msg = ($rep->Erreur != "") ? "CinetPay injoignable" : trim((isset($d["message"]) ? $d["message"] : "")." ".(isset($d["description"]) ? $d["description"] : "")) ;
		$this->DefinitEtatExecution("paiement_echoue", "Initialisation refusée : ".(($msg != "") ? $msg : "HTTP ".$rep->CodeHttp)) ;
		$this->SuitTransactCinetpay("initialisation", $donnees, $d) ;
		$this->AfficheErreurHtml() ;
		exit ;
	}

	// ----- 2. Vérification du statut auprès de CinetPay -----

	/**
	 * Interroge CinetPay et met à jour l'état : paiement_reussi, paiement_echoue, paiement_annule,
	 * paiement_exception (montant ou devise différents), paiement_expire ; sinon l'état reste en attente.
	 */
	protected function VerifieStatut()
	{
		$this->SynchroniseCompte() ;
		$t = $this->_Transaction ;
		$age = intval(date("U")) - intval($t->TimestampCreation) ;
		if($t->JetonPaiement == "")
		{
			// Jamais transmise à CinetPay (initialisation refusée, ou client parti avant la redirection)
			if(! in_array($this->_EtatExecution->Id, $this->EtatsFinals) && $t->TimestampCreation > 0 && $age > $this->DelaiExpirNonSoumise * 3600)
			{
				$this->DefinitEtatExecution("paiement_expire", "Transaction jamais transmise à CinetPay") ;
			}
			return ;
		}
		$rep = $this->CreeClientHttp()->PostJson($this->UrlApi."/payment/check", array(
			"apikey" => $this->_CompteMarchand->ApiKey,
			"site_id" => $this->_CompteMarchand->SiteId,
			"transaction_id" => $t->IdTransaction,
		)) ;
		$d = is_array($rep->Donnees) ? $rep->Donnees : array() ;
		$this->DerniereVerif = $d ;
		$this->Journalise("vérification ".$t->IdTransaction." : ".$this->ResumeReponse($rep)) ;
		if(! $rep->Aboutie() || count($d) == 0)
		{
			return ;
		}
		$code = isset($d["code"]) ? strval($d["code"]) : "" ;
		$data = (isset($d["data"]) && is_array($d["data"])) ? $d["data"] : array() ;
		$statut = isset($data["status"]) ? strtoupper(strval($data["status"])) : "" ;
		$message = trim((isset($d["message"]) ? $d["message"] : "").((isset($data["description"]) && is_scalar($data["description"])) ? " - ".$data["description"] : "")) ;
		if($code == "00" && $statut == "ACCEPTED")
		{
			$montant = isset($data["amount"]) ? intval(round(floatval($data["amount"]))) : -1 ;
			$devise = isset($data["currency"]) ? strtoupper(strval($data["currency"])) : "" ;
			$t->MoyenPaiement = isset($data["payment_method"]) ? (string) $data["payment_method"] : "" ;
			$t->DatePaiement = isset($data["payment_date"]) ? (string) $data["payment_date"] : "" ;
			if($montant == intval($t->Montant) && $devise == strtoupper($t->Monnaie))
			{
				$this->DefinitEtatExecution("paiement_reussi") ;
			}
			else
			{
				$this->DefinitEtatExecution("paiement_exception", "Montant ou devise différents : reçu ".$montant." ".$devise.", attendu ".intval($t->Montant)." ".$t->Monnaie) ;
			}
		}
		elseif($statut == "REFUSED")
		{
			$this->DefinitEtatExecution("paiement_echoue", "Paiement refusé (".$message.")") ;
		}
		elseif($statut == "CANCELED" || $statut == "CANCELLED" || $code == "627")
		{
			$this->DefinitEtatExecution("paiement_annule", "Paiement annulé (".$message.")") ;
		}
		elseif($t->TimestampCreation > 0 && $age > $this->DelaiExpirTransact * 3600)
		{
			$this->DefinitEtatExecution("paiement_expire", "Aucune confirmation de CinetPay après ".$this->DelaiExpirTransact." h (".$message.")") ;
		}
		else
		{
			// En attente du client (WAITING_FOR_CUSTOMER, PENDING…) : on attend la notification ou le prochain contrôle
			$this->_EtatExecution->MessageErreur = $message ;
			return ;
		}
		$this->SuitTransactCinetpay("verification", null, $d) ;
	}
	/** Résumé d'une réponse pour le journal (jamais la clé API) */
	protected function ResumeReponse($rep)
	{
		if($rep->Erreur != "")
		{
			return "erreur réseau : ".$rep->Erreur ;
		}
		$d = is_array($rep->Donnees) ? $rep->Donnees : array() ;
		$data = (isset($d["data"]) && is_array($d["data"])) ? $d["data"] : array() ;
		$elts = array("HTTP ".$rep->CodeHttp) ;
		foreach(array("code", "message", "description") as $c)
		{
			if(isset($d[$c]) && is_scalar($d[$c])) { $elts[] = $c."=".$d[$c] ; }
		}
		foreach(array("status", "amount", "currency", "payment_method") as $c)
		{
			if(isset($data[$c]) && is_scalar($data[$c])) { $elts[] = $c."=".$data[$c] ; }
		}
		return implode(" ", $elts) ;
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
	 * Sérialise le traitement d'une même transaction (notification et retour du client simultanés).
	 * Le verrou est libéré à la fin du script ou au verrou suivant.
	 */
	protected function Verrouille($idTransaction, $bloquant=true)
	{
		$chemin = sys_get_temp_dir()."/pv_cinetpay_".md5($this->SiteIdCompteMarchand."|".$idTransaction).".lock" ;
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
		}
	}
	/** Le paiement est acquis (ou à examiner) : plus besoin de redemander à CinetPay */
	protected function EtatAcquis()
	{
		return in_array($this->_EtatExecution->Id, array("paiement_reussi", "paiement_exception")) ;
	}

	// ----- 3. Notification serveur à serveur -----

	protected function SignatureNotificationValide()
	{
		$jeton = isset($_SERVER["HTTP_X_TOKEN"]) ? (string) $_SERVER["HTTP_X_TOKEN"] : "" ;
		if($jeton == "" && function_exists('getallheaders'))
		{
			foreach(getallheaders() as $nom => $valeur)
			{
				if(strtolower($nom) == "x-token") { $jeton = (string) $valeur ; }
			}
		}
		if($jeton == "")
		{
			return false ;
		}
		$chaine = "" ;
		foreach($this->ChampsSignature as $champ)
		{
			$chaine .= isset($_POST[$champ]) ? (string) $_POST[$champ] : "" ;
		}
		return hash_equals(hash_hmac('sha256', $chaine, $this->_CompteMarchand->SecretKey), strtolower(trim($jeton))) ;
	}
	protected function TraiteNotification()
	{
		$this->SynchroniseCompte() ;
		if(! isset($_SERVER["REQUEST_METHOD"]) || strtoupper($_SERVER["REQUEST_METHOD"]) != "POST")
		{
			// CinetPay teste la disponibilité de l'URL de notification
			$this->RepondNotification(200) ;
			return ;
		}
		$idTransaction = isset($_POST["cpm_trans_id"]) ? trim((string) $_POST["cpm_trans_id"]) : "" ;
		$siteId = isset($_POST["cpm_site_id"]) ? trim((string) $_POST["cpm_site_id"]) : "" ;
		if($idTransaction == "")
		{
			$this->RepondNotification(400, "cpm_trans_id manquant") ;
			return ;
		}
		if($siteId != "" && $siteId != (string) $this->_CompteMarchand->SiteId)
		{
			$this->Journalise("notification ".$idTransaction." rejetée : site ".$siteId." inconnu") ;
			$this->RepondNotification(403, "Site inconnu") ;
			return ;
		}
		if($this->_CompteMarchand->SecretKey != "" && ! $this->SignatureNotificationValide())
		{
			$this->Journalise("notification ".$idTransaction." rejetée : x-token invalide") ;
			$this->RepondNotification(401, "Signature invalide") ;
			return ;
		}
		$this->Verrouille($idTransaction) ;
		if(! $this->ChargeTransaction($idTransaction))
		{
			$this->Journalise("notification ".$idTransaction." : transaction inconnue") ;
			$this->RepondNotification(404, "Transaction inconnue") ;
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

	// ----- 4. Retour du client -----

	protected function RestaureTransactionEnCours()
	{
		$this->DetermineResultatPaiement() ;
		if($this->ValeurParamResultat == "")
		{
			return ;
		}
		$idTransaction = \Pv\Misc::_POST_def("transaction_id") ;
		if($idTransaction == "")
		{
			$idTransaction = \Pv\Misc::_GET_def("idTransact") ;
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
	 * Page affichée tant que CinetPay n'a pas tranché.
	 *
	 * @param string $urlSuivante URL de rafraîchissement ; vide quand on cesse d'attendre
	 */
	protected function CtnPageAttente($urlSuivante)
	{
		return '<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
'.(($urlSuivante != "") ? '<meta http-equiv="refresh" content="'.intval($this->IntervalleAttente).';url='.htmlspecialchars($urlSuivante).'">' : '').'
<title>'.htmlspecialchars($this->TitreSoumetFormPaiement).'</title>
</head>
<body align="center">
<h3>'.htmlspecialchars($this->TitreSoumetFormPaiement).'</h3>
<p>'.(($urlSuivante != "") ? 'V&eacute;rification de votre paiement en cours, veuillez patienter...' : 'Votre paiement est en cours de confirmation. Il sera pris en compte d&egrave;s sa validation.').'</p>
</body>
</html>' ;
	}

	// ----- 5. Tâche de contrôle -----

	protected function ControleTransactionEnAttente()
	{
		if(! $this->Verrouille($this->_Transaction->IdTransaction, false))
		{
			return ;
		}
		$this->SynchroniseCompte() ;
		$this->VerifieStatut() ;
	}

	// ----- Suivi détaillé (table facultative) -----

	/**
	 * @param string $etape
	 * @param array<string,mixed>|null $requete
	 * @param array<string,mixed> $reponse
	 */
	protected function SuitTransactCinetpay($etape, $requete, $reponse)
	{
		if($this->NomTableTransactCinetpay == "")
		{
			return ;
		}
		try
		{
			$bd = $this->CreeBdCinetpay() ;
			$t = $this->_Transaction ;
			if($etape == "initialisation")
			{
				if(is_array($requete)) { unset($requete["apikey"]) ; }
				$bd->RunSql(
					"insert into ".$bd->EscapeTableName($this->NomTableTransactCinetpay)." (id_transaction, date_envoi, designation, montant, monnaie, requete, ctn_res_retour)
values (".$bd->ParamPrefix."idTransact, ".$bd->SqlNow().", ".$bd->ParamPrefix."designation, ".$bd->ParamPrefix."montant, ".$bd->ParamPrefix."monnaie, ".$bd->ParamPrefix."requete, ".$bd->ParamPrefix."reponse)",
					array("idTransact" => $t->IdTransaction, "designation" => $t->Designation, "montant" => $t->Montant, "monnaie" => $t->Monnaie,
						"requete" => json_encode($requete), "reponse" => json_encode($reponse))
				) ;
				return ;
			}
			$data = (isset($reponse["data"]) && is_array($reponse["data"])) ? $reponse["data"] : array() ;
			$bd->RunSql(
				"update ".$bd->EscapeTableName($this->NomTableTransactCinetpay)." set date_retour=".$bd->SqlNow().", est_regle=".$bd->ParamPrefix."estRegle, est_annule=".$bd->ParamPrefix."estAnnule, ctn_res_retour=".$bd->ParamPrefix."ctnRetour, code_err_retour=".$bd->ParamPrefix."code, msg_err_retour=".$bd->ParamPrefix."msg where id_transaction=".$bd->ParamPrefix."idTransact",
				array(
					"idTransact" => $t->IdTransaction,
					"estRegle" => ($this->_EtatExecution->Id == "paiement_reussi") ? 1 : 0,
					"estAnnule" => in_array($this->_EtatExecution->Id, array("paiement_annule", "paiement_echoue", "paiement_expire")) ? 1 : 0,
					"ctnRetour" => json_encode($reponse),
					"code" => isset($reponse["code"]) ? (string) $reponse["code"] : "",
					"msg" => isset($data["status"]) ? (string) $data["status"] : (isset($reponse["message"]) ? (string) $reponse["message"] : ""),
				)
			) ;
		}
		catch(\Throwable $e)
		{
			$this->Journalise("suivi ".$etape." : ".$e->getMessage()) ;
		}
	}
}
