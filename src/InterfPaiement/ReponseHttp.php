<?php

namespace Pv\InterfPaiement ;

class ReponseHttp
{
	/** Code HTTP (0 si la requête n'a pas abouti) */
	public $CodeHttp = 0 ;
	/** Corps brut de la réponse */
	public $Corps = "" ;
	/** @var array<string,mixed>|null Corps décodé quand c'est du JSON */
	public $Donnees = null ;
	/** Erreur réseau (vide si la requête a abouti) */
	public $Erreur = "" ;

	public function Aboutie()
	{
		return $this->Erreur == "" && $this->CodeHttp > 0 ;
	}
}
