export default function LegalPage({ kind }) {
  if (kind === 'privacy') {
    return (
      <article className="traveler-legal">
        <h1>Confidentialité</h1>
        <p>TransportCI enregistre le nom, le numéro de téléphone et les réservations nécessaires pour émettre un billet.</p>
        <p>Le paiement est traité par GeniusPay. Le numéro de carte ou le code mobile money n’est pas stocké par TransportCI.</p>
        <p>Ces informations servent à la réservation, au contrôle du billet en gare et aux obligations comptables. Elles ne sont pas vendues.</p>
        <p>Pour consulter ou faire corriger votre compte, contactez la compagnie auprès de laquelle vous avez voyagé, depuis l’adresse indiquée sur votre billet.</p>
      </article>
    );
  }

  return (
    <article className="traveler-legal">
      <h1>Conditions d’utilisation</h1>
      <p>Le compte voyageur permet de rechercher un départ, de réserver un siège et de le payer.</p>
      <p>Le siège est retenu le temps du paiement. Sans confirmation GeniusPay sous 20 minutes, il redevient disponible.</p>
      <p>Un billet n’est valable qu’après confirmation du paiement. L’arrivée sur la page de retour ne suffit pas.</p>
      <p>L’annulation et le remboursement suivent le statut renvoyé par GeniusPay. Un billet déjà contrôlé en gare ne libère pas le siège.</p>
    </article>
  );
}
