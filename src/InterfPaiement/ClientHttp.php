<?php

namespace Pv\InterfPaiement ;

/**
 * Client HTTP minimal pour les API des prestataires de paiement (JSON ou formulaire),
 * avec délais bornés et vérification TLS.
 */
class ClientHttp
{
	/** Délai total de la requête, en secondes */
	public $Delai = 20 ;
	/** Délai de connexion, en secondes */
	public $DelaiConnexion = 10 ;
	public $VerifierTls = true ;

	/**
	 * @param string $url
	 * @param array<string,mixed> $donnees
	 * @param array<int,string> $entetes
	 * @return ReponseHttp
	 */
	public function PostJson($url, $donnees, $entetes=array())
	{
		$entetes[] = "Content-Type: application/json" ;
		$entetes[] = "Accept: application/json" ;
		// Corps vide : objet JSON « {} » (json_encode(array()) donnerait « [] »)
		return $this->Envoie("POST", $url, (is_array($donnees) && count($donnees) == 0) ? "{}" : json_encode($donnees), $entetes) ;
	}

	/**
	 * @param string $url
	 * @param array<int,string> $entetes
	 * @return ReponseHttp
	 */
	public function Get($url, $entetes=array())
	{
		$entetes[] = "Accept: application/json" ;
		return $this->Envoie("GET", $url, "", $entetes) ;
	}

	/**
	 * @param string $url
	 * @param array<string,mixed> $donnees
	 * @param array<int,string> $entetes
	 * @return ReponseHttp
	 */
	public function PostFormulaire($url, $donnees, $entetes=array())
	{
		$entetes[] = "Content-Type: application/x-www-form-urlencoded" ;
		$entetes[] = "Accept: application/json" ;
		return $this->Envoie("POST", $url, http_build_query($donnees), $entetes) ;
	}

	/**
	 * @param string $methode
	 * @param string $url
	 * @param string $corps
	 * @param array<int,string> $entetes
	 * @return ReponseHttp
	 */
	public function Envoie($methode, $url, $corps, $entetes=array())
	{
		$rep = new ReponseHttp() ;
		if(function_exists('curl_init'))
		{
			$ch = curl_init($url) ;
			if($methode != "GET")
			{
				curl_setopt($ch, CURLOPT_POSTFIELDS, $corps) ;
			}
			curl_setopt_array($ch, array(
				CURLOPT_CUSTOMREQUEST => $methode,
				CURLOPT_HTTPHEADER => $entetes,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_CONNECTTIMEOUT => $this->DelaiConnexion,
				CURLOPT_TIMEOUT => $this->Delai,
				CURLOPT_SSL_VERIFYPEER => $this->VerifierTls,
				CURLOPT_SSL_VERIFYHOST => $this->VerifierTls ? 2 : 0,
			)) ;
			$resultat = curl_exec($ch) ;
			if($resultat === false)
			{
				$rep->Erreur = curl_error($ch) ;
			}
			else
			{
				$rep->Corps = (string) $resultat ;
			}
			$rep->CodeHttp = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE)) ;
			// Poignée libérée automatiquement (curl_close est obsolète depuis PHP 8.5)
			unset($ch) ;
		}
		else
		{
			$ctx = stream_context_create(array(
				"http" => array(
					"method" => $methode, "header" => implode("\r\n", $entetes), "content" => ($methode != "GET") ? $corps : "",
					"timeout" => $this->Delai, "ignore_errors" => true, "follow_location" => 0,
				),
				"ssl" => array("verify_peer" => $this->VerifierTls, "verify_peer_name" => $this->VerifierTls),
			)) ;
			$resultat = @file_get_contents($url, false, $ctx) ;
			if($resultat === false)
			{
				$err = error_get_last() ;
				$rep->Erreur = ($err !== null) ? $err["message"] : "requête impossible" ;
			}
			else
			{
				$rep->Corps = $resultat ;
			}
			$entetesRep = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : null ;
			if(is_array($entetesRep) && count($entetesRep) > 0 && preg_match('/\s(\d{3})\s?/', $entetesRep[0], $m))
			{
				$rep->CodeHttp = intval($m[1]) ;
			}
			elseif($resultat !== false)
			{
				$rep->CodeHttp = 200 ;
			}
		}
		if($rep->Corps !== "")
		{
			$donnees = json_decode($rep->Corps, true) ;
			$rep->Donnees = is_array($donnees) ? $donnees : null ;
		}
		return $rep ;
	}
}
