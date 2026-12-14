const e=`# Rapport de campagne

Le **rapport** détaille les résultats d'une campagne envoyée, avec une comparaison à la moyenne de votre compte. Il se compose de cinq onglets. Pour une campagne qui n'est pas encore partie, la page vous renvoie vers la [configuration](help:campaign-setup).

## Les onglets

| Onglet | Contenu |
| --- | --- |
| Vue d'ensemble | Envoyés, Délivrés, Ouvertures uniques, Clics uniques, Désinscriptions, Plaintes, comparés à votre moyenne ; graphique par heure puis par jour |
| Délivrabilité | Messages distribués, rebonds et leurs causes |
| Ouvertures | Domaines, appareils et pays |
| Clics | Liens classés par nombre de clics |
| Désinscriptions | Qui s'est désabonné, et quand |

## Lire l'en-tête et « Envoyés »

- Dans l'en-tête, les balises de personnalisation de l'objet s'affichent en pastilles (par exemple « SOCIETE ») : c'est le modèle d'objet, chaque destinataire a reçu sa propre valeur.
- Sous **Envoyés**, **Restants** compte les messages pas encore partis ; sur une campagne terminée, le même chiffre s'intitule **En file d'attente**. Les contacts écartés au moment de l'envoi (liste noire) sont comptés à part, sous **Ignorés (liste noire)**, et ne figurent plus dans « Restants ».

## Pas à pas

1. Commencez par la **Vue d'ensemble** : repérez les écarts à la moyenne.
2. Passez à **Clics** pour savoir quels liens ont intéressé vos contacts.
3. Consultez **Délivrabilité** si le taux de livraison est faible.
4. Cliquez sur **Voir les contacts** pour créer un [segment](help:segments) (par exemple « a ouvert la campagne X ») à recibler.
5. **Exporter** télécharge l'onglet en CSV ; **Comparer** met plusieurs campagnes côte à côte.

## Rapport PDF

Le bouton **Rapport PDF** ouvre un menu :

| Choix | Contenu du PDF |
| --- | --- |
| Rapport complet | La synthèse (page 1), puis une partie par onglet : indicateurs, graphiques et tableaux de la Vue d'ensemble, de la Délivrabilité, des Ouvertures, des Clics et des Désinscriptions |
| Synthèse (1 page) | Indicateurs clés, statistiques détaillées et les deux graphiques de la page 1 |
| Personnaliser… | Cochez les parties à inclure, saisissez le nom de l'entreprise à afficher, et choisissez d'ajouter ou non la liste des désinscrits |

- Le PDF reprend les chiffres du rapport en ligne. Les sélecteurs de la page deviennent du contenu fixe : le graphique dans le temps est par heure s'il tient sur une page, sinon par jour, et chaque graphique est suivi de son tableau.
- La page 1 calcule les taux sur les e-mails **envoyés** (comme le rapport e-mail habituel) ; les parties suivantes, comme la page en ligne, calculent le taux d'ouverture sur les e-mails **livrés**.
- La liste des désinscrits contient des données personnelles : elle n'est jamais incluse par défaut, demande le droit de voir les contacts, et son export est enregistré dans le journal d'audit.
- La carte des clics reste disponible uniquement en ligne.

## Conseils

- Les ouvertures sont indicatives : certains clients de messagerie préchargent les images.
- Un taux de plaintes ou de rebonds élevé appelle un nettoyage de la liste et une vérification du [domaine](help:domains).
- Pour une vue multi-campagnes ou multi-comptes, utilisez les [Rapports](help:reporting).

Retour : [Campagnes](help:campaigns).
`;export{e as default};
