# Optimiseur de base de données pour PrestaShop 9

**HD Cart Cleanup** (`hdcartcleanup`) permet de supprimer les paniers sans commande et les anciennes données de navigation ou de journalisation. Depuis le back-office, tu choisis ce que tu veux conserver et pendant combien de temps. Le module affiche le nombre de lignes éligibles avant toute suppression.

Tu peux lancer un nettoyage ponctuel ou programmer des passages réguliers avec une tâche cron. Les deux modes ont leurs propres cases de sélection et partagent les mêmes champs de délai.

## Aperçu de la configuration

![Délais, compteurs et sélection du nettoyage manuel ou par cron](docs/configuration.png)

*Capture de démonstration avec des données fictives.*

## Installation

1. Ouvre [la dernière version publiée](https://github.com/gringo1er-rgb/hdcartcleanup/releases/latest) et télécharge le ZIP `hdcartcleanup` dans **Assets**.
2. Dans PrestaShop 9, ouvre **Modules → Gestionnaire de modules → Installer un module** et sélectionne le ZIP.
3. Ouvre **Optimiseur de base de données → Configurer**. En multiboutique, sélectionne d’abord une boutique précise.

## Quelles données peut-on supprimer ?

Chaque catégorie dispose d’un délai de **0 à 36 500 jours**, fixé à **90 jours** par défaut. Le compteur **À supprimer** se recalcule quand tu modifies le délai. Il indique le nombre de lignes éligibles à cet instant, avant le traitement des autres catégories.

| Catégorie | Critère de suppression |
| --- | --- |
| Paniers abandonnés | Dernière modification antérieure ou égale au seuil. Le module vérifie à nouveau l’éligibilité avant d’appeler la suppression native de PrestaShop. Tout panier lié à une commande est conservé, quel que soit le statut de celle-ci. |
| Journaux PrestaShop | Entrées du journal de la base de données selon leur date de création. |
| Historique des connexions | Connexions selon leur date d’enregistrement. |
| Pages consultées | Visites selon l’heure de fin ou, si elle manque, l’heure de début. |
| Sources de connexion | Origines des visites selon leur date d’enregistrement. |
| Sessions des visiteurs sans compte | Fiches de visiteurs anonymes sans panier. Avec un délai positif, elles doivent aussi être sans connexion enregistrée. |

**Attention au réglage de 0 jour.** Il permet de supprimer les données éligibles jusqu’à l’instant présent, y compris les paniers sans commande encore utilisés. La suppression est définitive et le nettoyage des historiques peut modifier les statistiques de fréquentation. Sauvegarde la base avant le premier passage.

### Comment le module date les visiteurs anonymes

PrestaShop ne fournit pas de date de création dans la table `guest`. Pour un délai positif, le module mémorise donc le premier repérage d’un visiteur sans compte, sans panier et sans connexion. Ce repérage se fait à l’enregistrement des réglages ou lors d’un nettoyage de cette catégorie. Le premier passage peut ainsi afficher zéro suppression.

À **0 jour**, un visiteur sans compte ni panier peut être supprimé même si une connexion lui est associée. En multiboutique, cette catégorie est indisponible. Le module conserve aussi les connexions qui ont encore des pages ou des sources associées pour préserver leur rattachement à la boutique.

## Nettoyage manuel

1. Modifie les délais et vérifie les compteurs.
2. Coche les catégories souhaitées dans **Suppression manuelle**. La case **Tout sélectionner** agit uniquement sur cette colonne.
3. Confirme la suppression définitive, puis clique sur **Supprimer les données sélectionnées**.

Le nettoyage manuel utilise les délais affichés, même si tu ne les as pas enregistrés. Par exemple, pour supprimer uniquement les journaux de plus de 30 jours, saisis **30** sur cette ligne et coche uniquement **Journaux PrestaShop** dans la colonne manuelle.

Le module traite les données par lots et indique les quantités supprimées, restantes et en erreur. Sur une base volumineuse, relance le nettoyage si des lignes restent à traiter.

## Nettoyage automatique par cron

Le cron est désactivé à l’installation. Les paniers sont présélectionnés dans sa colonne.

1. Choisis les catégories dans la colonne **Cron** et règle leurs délais de conservation.
2. Coche **Autoriser le nettoyage par cron**, puis clique sur **Enregistrer les réglages**.
3. Copie l’**URL de la tâche cron** dans le planificateur de ton hébergeur et choisis la fréquence d’exécution. Le planificateur doit appeler cette URL en HTTP GET.

L’URL contient un jeton secret propre à la boutique. Chaque appel autorisé déclenche une suppression avec les réglages enregistrés et renvoie un bilan JSON par catégorie. Les champs `supprimes`, `restants` et `erreurs` permettent de suivre le résultat. Un verrou empêche deux nettoyages simultanés sur la même base.
