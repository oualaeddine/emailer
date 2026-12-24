const e=`# Annuaire PageJaunes

La page **Annuaire PageJaunes** interroge l'annuaire professionnel algérien depuis l'application. Elle sert à identifier des entreprises par métier, par nom ou par code d'activité, et à voir immédiatement lesquelles publient une adresse e-mail exploitable pour une campagne B2B.

![Recherche dans l'annuaire PageJaunes](/docs/screenshots/pagejaunes-search/01-search.png)

## Lancer une recherche

Combinez les filtres puis cliquez sur **Rechercher** (ou appuyez sur Entrée) :

| Filtre | Usage |
| --- | --- |
| Recherche | Nom, abréviation ou code de l'entreprise, par exemple \`Menuiserie Bejaia\`. |
| Secteur | Liste déroulante des secteurs d'activité, regroupés par famille. Tapez quelques lettres pour filtrer la liste ; vous pouvez en cocher plusieurs. L'arbre des secteurs à gauche fait la même chose. |
| Wilaya, localité, forme juridique | Pour cibler une zone ou un type d'entreprise. |
| Distributeur, Exportateur, Importateur, Producteur | Pour ne garder que les entreprises qui ont ce profil. |

Seules les entreprises qui publient au moins une adresse e-mail sont affichées : les autres ne pourraient pas recevoir de campagne.

## Lire une fiche entreprise

Chaque résultat est présenté sous forme de carte contenant :

| Élément | Contenu |
| --- | --- |
| Titre | La raison sociale, ou l'abréviation si le nom complet n'est pas publié. |
| Localisation | Localité et wilaya, par exemple « Akbou, Bejaia ». |
| Adresse | L'adresse postale, quand elle est renseignée. |
| Étiquettes d'activité | Distributeur, Exportateur, Importateur, Producteur — une ou plusieurs, selon l'entreprise. |
| E-mails | Les adresses publiées, une par ligne. |

## Utiliser les étiquettes d'activité

Les étiquettes affinent le ciblage sans requête supplémentaire. Si vous vendez des machines-outils, une entreprise marquée **Producteur** est un prospect plus pertinent qu'une entreprise marquée **Distributeur** seulement. Pour une offre de logistique, ce sont les **Importateur** et **Exportateur** qui comptent.

## Des résultats à la base de destinataires

Deux façons d'ajouter les entreprises trouvées à une liste :

- **Quelques entreprises** : cochez-les (ou **Tout sélectionner sur cette page**), puis cliquez sur **Assigner à une liste**. Les contacts sont ajoutés immédiatement.
- **Tous les résultats** : cliquez sur **Sélectionner les N résultats** puis **Assigner à une liste**, ou directement sur **Ajouter les N résultats à une liste**. Toutes les entreprises qui correspondent aux filtres, sur toutes les pages, sont importées en arrière-plan. Suivez la progression dans [Imports](help:recipients-import) ; l'import y apparaît avec le statut « Collecte Pages Jaunes », puis « Import en cours ». La limite est de 50 000 entreprises par import : au-delà, affinez les filtres.

Dans les deux cas, choisissez une ou plusieurs listes existantes ou créez-en une nouvelle. Les contacts déjà présents dans votre base gardent leurs informations ; ils sont simplement ajoutés aux listes choisies.

## Bonnes pratiques

- Travaillez par lots homogènes : un métier et une wilaya à la fois, par exemple « menuiserie » à Bejaia. Le message qui suivra sera bien plus pertinent qu'un envoi générique.
- Ne conservez que des adresses professionnelles publiées (\`contact@\`, \`commercial@\`, \`info@\`). Une prospection B2B ciblée obtient de bien meilleurs résultats qu'un envoi massif indifférencié.
- Vérifiez que l'entreprise ne figure pas déjà dans vos [Destinataires](help:recipients) avant de la ressaisir.

## En cas de problème

- **« Aucun résultat. »** : les filtres sont trop restrictifs, ou aucune entreprise correspondante ne publie d'e-mail. Retirez un filtre ou essayez un mot-clé plus court, \`menuis\` plutôt que \`menuiserie industrielle\`.
- **Le bouton Rechercher ne réagit pas** : aucun filtre n'est choisi, ou une recherche est déjà en cours.
- **« La limite est de 50 000 » en ajoutant tous les résultats** : ajoutez un filtre (wilaya, secteur…) pour réduire le nombre d'entreprises.
- **L'import est en « Échec » dans Imports** : la base Pages Jaunes était injoignable pendant la collecte. Relancez l'ajout un peu plus tard.
- **Une même entreprise apparaît plusieurs fois** : l'annuaire peut contenir plusieurs établissements. Choisissez celui dont la localisation correspond à votre cible.
`;export{e as default};
