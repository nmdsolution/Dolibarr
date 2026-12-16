# Portage des développements KMS vers Lekolos

Branche : `feature/lekolos-port-kms` (base : `feature/lekolosv1`, Dolibarr 17.0.0).

## Ce qui a été repris de KMS

| Domaine | Fichiers | Origine KMS |
|---|---|---|
| Module StockAlert (seuils, reliquats, widget accueil, PDF) | `custom/stockalert/` | 88ea89ba, tickets 44 à 48 |
| Module ProjectAnalytic (dépenses analytiques, lignes de détail, produit) | `custom/projectanalytic/` | 32076c16, 0652789d, afaddc2f, 0fdd75a0, tickets 54 et 56 |
| Module SupplierInvFields (Client et Tag sur factures fournisseur) | `custom/supplierinvfields/` | 5241820a, ticket 53 |
| Module KmsPdfBands (bandeaux haut/bas sur les PDF) | `custom/kmspdfbands/`, `core/lib/pdf.lib.php` | 63026b7d, 5335d9c9, ticket 52 |
| Module AiAssistant (assistant Gemini en lecture seule) | `custom/aiassistant/` | 0f9ba6e2, 903fbf06 et dernières modifications non commitées |
| PDF bon de livraison Typhon, proforma, eratosthene | `core/modules/delivery/doc/pdf_typhon.modules.php`, `core/modules/commande/doc/` | 7251dfd3, tickets 49 et 50 |
| PDF facture (crabe), facture fournisseur (canelle), commande fournisseur (muscadet) : en-tête/pied image + slogan + bandeaux | `core/modules/.../doc/` (images par instance, voir plus bas) | production KMS + 5335d9c9 |
| Traductions bon de livraison / signatures | `langs/*/sendings.lang` | 7251dfd3 |
| Photo de profil utilisateur (message d'erreur, pas de photo fantôme) | `user/card.php` | 1ce8501c, ticket 55 |
| Statistiques : espace avant `<?php` qui renvoyait au login | `statistiques/top_produits.php`, `statistiques/delai_paiement_client.php` | 903fbf06 |
| Tickets : temps consommé en heures/minutes | `ticket/card.php`, `ticket/class/ticket.class.php`, `core/class/html.formticket.class.php` | production KMS, tickets 25/27 |

L'assistant IA utilise le nom de la société configurée dans Dolibarr (au lieu de « KMS » en dur).

## Volontairement non repris

- `projet/list.php` : Lekolos a déjà sa propre version avec filtre Ville, Montant facturé, Montant encaissé, Créance et bloc de totaux (équivalent du commit KMS 732a24c9).
- `compta/bank/card.php` : la version Lekolos (commit `start`) est plus récente que celle de KMS.
- Fichiers hérités de Dolibarr 12 présents dans KMS (`ticket/class/actions_ticket.class.php`, `ticket/class/utils_diff.class.php`, `core/modules/delivery/mod_livraison_*.php`, modèles `pdf_rouget` / `pdf_merou` v12, `statistiques/sql/*` du modèle de module) : ce ne sont pas des développements, la version v17 de Lekolos est conservée.

## À faire sur la base Lekolos

1. Ajouter la colonne du temps consommé sur les tickets (sinon la création et la modification de ticket échouent) :

   ```sql
   ALTER TABLE llx_ticket ADD COLUMN time_spent integer DEFAULT 0 COMMENT 'Temps consommé en secondes';
   ```

2. Configuration > Modules : activer **StockAlert**, **ProjectAnalytic**, **SupplierInvFields**, **AiAssistant** (crée les tables et les droits), puis attribuer les droits aux utilisateurs.
3. AiAssistant : saisir la clé API Gemini dans la page de configuration du module.
4. KmsPdfBands : à activer seulement si les bandeaux doivent apparaître sur les PDF.

## Identité visuelle (en-têtes et pieds de page PDF)

Aucune image KMS n'est livrée dans ce dépôt. Les modèles facture (crabe), bon de livraison (typhon), facture fournisseur (canelle) et commande fournisseur (muscadet) prennent l'identité de la société configurée dans Dolibarr (Accueil > Configuration > Société/Organisation) :

- En-tête : image `pdf_header.png` (ou `.jpg`) si elle existe, sinon le logo de la société.
- Pied de page : image `pdf_footer.png` (ou `.jpg`) si elle existe, sinon le pied de page standard de Dolibarr (nom, adresse, identifiants professionnels de la société).
- Avec le module KmsPdfBands : `pdf_header_band.png`, `pdf_footer_band.png` et `pdf_logo.png` (sinon le logo de la société).

Les bandeaux Lekolos (`pdf_header.png`, `pdf_footer.png`, faits à partir du logo Lekolos) sont livrés dans `theme/common/brand/`. Une image de même nom déposée sur le serveur dans `documents/mycompany/logos/` est prioritaire (pour changer de bandeau sans toucher au code). Les images sont affichées sur la largeur de la page en gardant leurs proportions.

Textes (`langs/*/sendings.lang`) : `CustomerApreciation` (« Be a %s customer ») et `SignatureCompanyNameAndSignature` (« %s (Nom et signature) ») reprennent le nom de la société. `TagLine` (slogan santé) est commun aux deux sociétés ; à modifier si besoin.
