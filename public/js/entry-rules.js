// Point d'entrée de la tablette : décisions en fonctions pures (tests/js/entry-rules.test.js).

/** Écran de chaque rôle, à partir des adresses de la page (data-till-url…). */
export function screenFor(role, urls) {
  return { caisse: urls.tillUrl, cuisine: urls.kitchenUrl, affichage: urls.arrivalsUrl }[role] ?? null;
}

/**
 * Où va une tablette qui s'ouvre ? L'écran de son rôle ; la page de jumelage si elle n'est pas
 * jumelée, ou si le serveur a refusé son jumelage la dernière fois.
 * @param {{refused?: string, device?: {role?: string}}|null} pairing
 */
export function entryUrl(pairing, urls) {
  return (pairing && !pairing.refused && screenFor(pairing.device?.role, urls)) || urls.pairUrl;
}

/** Message bref sur l'écran du rôle, juste après le jumelage. */
export function welcomeMessage(device, previousName = null) {
  const message = `Tablette jumelée : ${device.name}`;
  return previousName ? `${message}. Pensez à révoquer « ${previousName} » dans l'administration.` : message;
}

/** Commandes encore dans la tablette alors qu'elle n'est plus jumelée ; null s'il n'y en a pas. */
export function keptOrdersMessage(count) {
  if (!Number.isFinite(count) || count < 1) {
    return null;
  }
  const kept = count > 1 ? `${count} commandes encaissées restent gardées` : "1 commande encaissée reste gardée";
  return `${kept} dans cette tablette. Rien n'est effacé : prévenez le ou la responsable avant de la jumeler à nouveau. Une fois jumelée comme caisse, elle les affichera « À vérifier ».`;
}

/**
 * iPhone et iPad : Safari et l'application installée ne partagent pas leur jumelage, et un code ne
 * sert qu'une fois. Le lien du QR code s'ouvre toujours dans Safari : il faut demander avant de
 * consommer le code. standalone : navigator.standalone, absent sur les autres appareils.
 */
export function mustAskBeforePairing(standalone) {
  return standalone === false;
}
