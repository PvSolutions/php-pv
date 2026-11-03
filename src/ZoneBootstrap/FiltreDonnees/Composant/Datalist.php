<?php

namespace Pv\ZoneBootstrap\FiltreDonnees\Composant ;

class Datalist extends \Pv\ZoneWeb\FiltreDonnees\Composant\ZoneBoiteSelect
{
	public $TypeElementFormulaire = "text" ;
	protected function RenduListeElements()
	{
		$this->CorrigeIDsElementHtml() ;
		$ctn = '' ;
		$ctn .= $this->RenduFoncJs() ;
		$ctn .= $this->RenduLiens() ;
		$ctn .= '<input name="'.htmlspecialchars($this->NomElementHtml).'"' ;
		$ctn .= ' id="'.$this->IDInstanceCalc.'"' ;
		$ctn .= ' type="'.$this->TypeElementFormulaire.'"' ;
		$ctn .= ' list="'.$this->IDInstanceCalc.'Options"' ;
		$ctn .= $this->RenduAttrStyleCSS() ;
		$ctn .= $this->RenduAttrsSupplHtml() ;
		$valeurEnc = ($this->Valeur != "") ? htmlspecialchars($this->Valeur) : "" ;
		$ctn .= ' value="'.$valeurEnc.'"' ;
		$ctn .= ' />' ;
		$ctn .= '<datalist id="'.$this->IDInstanceCalc.'Options">'.PHP_EOL ;
		if($this->InclureElementHorsLigne)
		{
			$ligne = array(
				$this->NomColonneValeur => $this->ValeurElementHorsLigne,
				$this->NomColonneLibelle => $this->LibelleElementHorsLigne,
				$this->NomColonneExtra => $this->ExtraElementHorsLigne,
			) ;
			$ctn .= $this->RenduElement($this->ValeurElementHorsLigne, $this->LibelleElementHorsLigne, $ligne, 0) ;
		}
		$this->OuvreRequeteSupport() ;
		while($ligne = $this->LitRequeteSupport())
		{
			$valeur = $this->ExtraitValeur($ligne, $this->NomColonneValeur) ;
			$libelle = $this->ExtraitValeur($ligne, $this->NomColonneLibelle) ;
			$ctn .= $this->RenduElement($valeur, $libelle, $ligne, $this->RequeteSupport->Position) ;
		}
		$this->FermeRequeteSupport() ;
		$ctn .= '</datalist>' ;
		return $ctn ;
	}
	protected function RenduElement($valeur, $libelle, $ligne, $position=0)
	{
		$ctn = '' ;
		$ctn .= '<option' ;
		$ctn .= ' value="'.htmlentities($valeur).'"' ;
		$ctn .= '>' ;
		$ctn .= htmlentities($libelle) ;
		$ctn .= '</option>'.PHP_EOL ;
		return $ctn ;
	}
}
