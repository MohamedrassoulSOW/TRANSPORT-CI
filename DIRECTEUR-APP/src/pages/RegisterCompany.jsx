import React, { useState } from 'react';
import { useNavigate, Link } from 'react-router-dom';
import { User, Mail, Lock, ArrowRight, Eye, EyeOff, CheckCircle2 } from 'lucide-react';
import { resolveApiMobileUrl } from '../services/api';

export default function RegisterCompany() {
  const navigate = useNavigate();

  const [form, setForm] = useState({
    fullName: '',
    phone: '',
    email: '',
    password: '',
    acceptTerms: false,
  });

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [showPassword, setShowPassword] = useState(false);

  const update = (field) => (e) => {
    setForm({ ...form, [field]: e.target.value });
    if (error) setError('');
  };

  const handleSubmit = async (e) => {
    e.preventDefault();

    if (!form.fullName.trim() || !form.phone.trim() || !form.email.trim() || !form.password.trim()) {
      setError('Veuillez renseigner tous les champs obligatoires.');
      return;
    }

    if (!form.acceptTerms) {
      setError('Veuillez accepter les conditions d’utilisation.');
      return;
    }

    setLoading(true);

    try {
      const parts = form.fullName.trim().split(' ');
      const response = await fetch(resolveApiMobileUrl('company_register.php'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          first_name: parts[0] || form.fullName,
          last_name: parts.slice(1).join(' ') || parts[0],
          email: form.email.trim(),
          password: form.password,
          phone: form.phone.trim(),
        }),
      });

      const resData = await response.json().catch(() => null);
      if (!response.ok || !resData?.success) {
        throw new Error(resData?.message || 'Impossible de créer le compte. Veuillez réessayer.');
      }

      localStorage.removeItem('company_register_name');
      if (resData.otp_code) {
        sessionStorage.setItem('company_register_otp', String(resData.otp_code));
      } else {
        sessionStorage.removeItem('company_register_otp');
      }
      localStorage.setItem('company_register_manager', form.fullName.trim());
      localStorage.setItem('company_register_phone', form.phone.trim());
      localStorage.setItem('company_register_email', form.email.trim());
      localStorage.setItem('company_registration_pending', 'true');
      localStorage.removeItem('company_verified');
      navigate(`/verify?phone=${encodeURIComponent(form.phone.trim())}`);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Une erreur est survenue lors de l’inscription.');
    } finally {
      setLoading(false);
    }
  };

  return (
    <main className="company-register-page">
      <div className="company-register-layout">
        <aside className="company-register-intro">
          <Link to="/" className="company-register-brand" aria-label="Transport CI, accueil">
            <img src="/transportci-logo.svg" alt="Transport CI" />
          </Link>
          <p className="company-register-eyebrow">ESPACE PARTENAIRE</p>
          <h1>Inscrire votre compagnie</h1>
          <p className="company-register-description">
            Créez votre accès directeur pour gérer votre flotte, vos gares et commercialiser vos billets.
          </p>
          <ul className="company-register-benefits">
            <li><CheckCircle2 size={18} aria-hidden="true" /> Un espace de gestion pour votre compagnie</li>
            <li><CheckCircle2 size={18} aria-hidden="true" /> Une inscription simple depuis votre appareil</li>
          </ul>
        </aside>

        <section className="company-register-card" aria-labelledby="company-register-form-title">
          <div className="company-register-card-heading">
            <span>CRÉER UN ESPACE</span>
            <h2 id="company-register-form-title">Vos informations</h2>
            <p>Les champs marqués d’un astérisque sont obligatoires.</p>
          </div>

          {error && (
            <div className="company-register-error" role="alert">
              {error}
            </div>
          )}

          <form onSubmit={handleSubmit} className="company-register-form">
            <div className="company-register-field company-register-field-full">
              <label htmlFor="manager-name">Nom complet du responsable <span>*</span></label>
              <div className="company-register-input-wrap">
                <User size={18} aria-hidden="true" />
                <input
                  id="manager-name"
                  name="fullName"
                  type="text"
                  required
                  autoComplete="name"
                  value={form.fullName}
                  onChange={update('fullName')}
                  placeholder="Ex. Marc Kouadio"
                />
              </div>
            </div>

            <div className="company-register-field">
              <label htmlFor="company-phone">Numéro de téléphone <span>*</span></label>
              <div className="company-register-input-wrap company-register-phone-wrap">
                <span className="company-register-country" aria-label="Indicatif Côte d’Ivoire">
                  <span aria-hidden="true">🇨🇮</span> +225
                </span>
                <input
                  id="company-phone"
                  name="phone"
                  type="tel"
                  required
                  autoComplete="tel"
                  inputMode="tel"
                  value={form.phone}
                  onChange={update('phone')}
                  placeholder="07 12 34 56 78"
                />
              </div>
            </div>

            <div className="company-register-field">
              <label htmlFor="company-email">Adresse e-mail professionnelle <span>*</span></label>
              <div className="company-register-input-wrap">
                <Mail size={18} aria-hidden="true" />
                <input
                  id="company-email"
                  name="email"
                  type="email"
                  required
                  autoComplete="email"
                  inputMode="email"
                  value={form.email}
                  onChange={update('email')}
                  placeholder="direction@compagnie.ci"
                />
              </div>
            </div>

            <div className="company-register-field company-register-field-full">
              <label htmlFor="company-password">Mot de passe <span>*</span></label>
              <div className="company-register-input-wrap">
                <Lock size={18} aria-hidden="true" />
                <input
                  id="company-password"
                  name="password"
                  type={showPassword ? 'text' : 'password'}
                  required
                  minLength={6}
                  autoComplete="new-password"
                  value={form.password}
                  onChange={update('password')}
                  placeholder="6 caractères minimum"
                />
                <button
                  type="button"
                  className="company-register-password-toggle"
                  onClick={() => setShowPassword((visible) => !visible)}
                  aria-label={showPassword ? 'Masquer le mot de passe' : 'Afficher le mot de passe'}
                  aria-pressed={showPassword}
                >
                  {showPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                </button>
              </div>
              <p className="company-register-hint">6 caractères minimum.</p>
            </div>

            <label className="company-register-terms">
              <input
                type="checkbox"
                checked={form.acceptTerms}
                onChange={(e) => setForm({ ...form, acceptTerms: e.target.checked })}
              />
              <span>J’accepte les conditions générales d’utilisation de TransportCI.</span>
            </label>

            <button type="submit" className="company-register-submit" disabled={loading}>
              {loading ? 'Création du compte...' : 'Continuer vers la vérification'}
              {!loading && <ArrowRight size={18} aria-hidden="true" />}
            </button>

            <p className="company-register-footer">
              Déjà un compte compagnie ? <Link to="/login">Se connecter</Link>
            </p>
          </form>
        </section>
      </div>
    </main>
  );
}
