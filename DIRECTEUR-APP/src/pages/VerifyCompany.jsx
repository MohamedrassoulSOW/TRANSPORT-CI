import React, { useState, useRef, useEffect } from 'react';
import { useNavigate, useSearchParams, Link } from 'react-router-dom';
import { resolveApiMobileUrl, tokenManager } from '../services/api';

const CODE_LENGTH = 6;

export default function VerifyCompany() {
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();

  const rawPhone = searchParams.get('phone') || localStorage.getItem('company_register_phone') || '';
  const email = localStorage.getItem('company_register_email') || '';
  const isRegistrationPending = localStorage.getItem('company_registration_pending') === 'true';

  const [digits, setDigits] = useState(Array(CODE_LENGTH).fill(''));
  const [activeIndex, setActiveIndex] = useState(0);
  const [loading, setLoading] = useState(false);
  const [feedback, setFeedback] = useState('');
  const [feedbackType, setFeedbackType] = useState('error');
  const [timer, setTimer] = useState(45);
  const [devCode, setDevCode] = useState(() => sessionStorage.getItem('company_register_otp') || '');

  const inputsRef = useRef([]);

  useEffect(() => {
    if (timer <= 0) return;
    const interval = setInterval(() => setTimer((t) => t - 1), 1000);
    return () => clearInterval(interval);
  }, [timer]);

  const handleChange = (e, index) => {
    const val = e.target.value.replace(/\D/g, '');

    // Handle paste of multiple characters
    if (val.length > 1) {
      const newDigits = [...digits];
      for (let i = 0; i < CODE_LENGTH; i++) {
        newDigits[i] = val[i] || '';
      }
      setDigits(newDigits);
      const nextIdx = Math.min(val.length, CODE_LENGTH - 1);
      setActiveIndex(nextIdx);
      inputsRef.current[nextIdx]?.focus();
      return;
    }

    const lastChar = val.slice(-1);
    const newDigits = [...digits];
    newDigits[index] = lastChar;
    setDigits(newDigits);

    if (lastChar && index < CODE_LENGTH - 1) {
      setActiveIndex(index + 1);
      inputsRef.current[index + 1]?.focus();
    }
  };

  const handleKeyDown = (e, index) => {
    if (e.key === 'Backspace' && !digits[index] && index > 0) {
      setActiveIndex(index - 1);
      inputsRef.current[index - 1]?.focus();
    }
  };

  const handleVerify = async (e) => {
    e.preventDefault();
    const code = digits.join('');
    if (code.length !== CODE_LENGTH) {
      setFeedbackType('error');
      setFeedback('Veuillez saisir les 6 chiffres du code reçu.');
      return;
    }

    setLoading(true);
    setFeedback('');

    try {
      const response = await fetch(resolveApiMobileUrl('verify.php'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({
          phone: rawPhone,
          email,
          code: code,
        }),
      });

      const resData = await response.json().catch(() => null);

      if (!response.ok || !resData?.success) {
        throw new Error(resData?.message || 'Code de vérification incorrect.');
      }

      if (resData.token) {
        await tokenManager.setToken(resData.token);
      }
      if (resData.user) {
        tokenManager.setUser(resData.user);
      }

      localStorage.setItem('company_verified', 'true');
      localStorage.removeItem('company_registration_pending');
      sessionStorage.removeItem('company_register_otp');
      navigate('/onboarding/start');
    } catch (err) {
      setFeedbackType('error');
      setFeedback(err.message || 'Code de vérification invalide.');
    } finally {
      setLoading(false);
    }
  };

  const handleResend = async (e) => {
    e.preventDefault();
    if (timer > 0) return;
    setTimer(45);
    try {
      const response = await fetch(resolveApiMobileUrl('resend_otp.php'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({
          phone: rawPhone,
          email,
        }),
      });
      const data = await response.json().catch(() => null);
      if (!response.ok || !data?.success) {
        throw new Error(data?.message || 'Impossible de renvoyer le code pour le moment.');
      }
      if (data.otp_code) {
        sessionStorage.setItem('company_register_otp', String(data.otp_code));
        setDevCode(String(data.otp_code));
      }
      setFeedbackType('success');
      setFeedback(data.message || 'Un nouveau code a été envoyé.');
    } catch (err) {
      setFeedbackType('error');
      setFeedback(err instanceof Error ? err.message : 'Impossible de renvoyer le code pour le moment.');
    }
    setTimeout(() => setFeedback(''), 4000);
  };

  if (!isRegistrationPending || !rawPhone || !email) {
    return (
      <div className="min-h-screen bg-[#F8FAFC] flex items-center justify-center p-4 antialiased font-sans">
        <div className="w-full max-w-[480px] bg-white rounded-2xl p-8 sm:p-10 shadow-[0_4px_25px_rgba(0,0,0,0.04)] border border-slate-100">
          <h1 className="text-[28px] font-bold text-slate-900 mb-2">Aucune inscription à vérifier</h1>
          <p className="text-slate-500 text-[15px] leading-relaxed mb-6">
            Créez votre compte pour recevoir un code de vérification.
          </p>
          <Link to="/register" className="text-[#2563EB] font-medium hover:underline">
            Créer un compte compagnie
          </Link>
        </div>
      </div>
    );
  }

  return (
    <div className="min-h-screen bg-[#F8FAFC] flex items-center justify-center p-4 antialiased font-sans">
      <div className="w-full max-w-[480px] bg-white rounded-2xl p-8 sm:p-10 shadow-[0_4px_25px_rgba(0,0,0,0.04)] border border-slate-100 transition-all">
        {/* Top Brand */}
        <Link
          to="/"
          className="inline-block mb-3 hover:opacity-85 transition"
        >
          <img src="/transportci-logo.svg" alt="Transport CI" className="h-[72px] w-[170px] object-contain object-left" />
        </Link>

        {/* Heading */}
        <h1 className="text-[28px] sm:text-[32px] font-bold text-slate-900 tracking-[-0.02em] leading-tight mb-2">
          Vérifiez votre compte
        </h1>

        {/* Subtitle */}
        <p className="text-slate-500 text-[15px] leading-relaxed mb-8">
          {devCode
            ? `Le mail n’a pas pu partir. Saisissez ce code pour continuer : ${devCode}`
            : `Un code a été envoyé à ${email}.`}
        </p>

        {/* Form */}
        <form onSubmit={handleVerify}>
          {/* 6 Digit Cells */}
          <div className="flex items-center gap-2.5 sm:gap-3 mb-6">
            {digits.map((digit, idx) => {
              const isFocused = activeIndex === idx;
              return (
                <div
                  key={idx}
                  className={`w-[48px] h-[56px] sm:w-[52px] sm:h-[58px] rounded-xl border flex items-center justify-center transition-all ${
                    isFocused
                      ? 'border-[#2563EB] ring-2 ring-blue-100/80 bg-white'
                      : 'border-slate-200 bg-white hover:border-slate-300'
                  }`}
                  onClick={() => inputsRef.current[idx]?.focus()}
                >
                  <input
                    ref={(el) => (inputsRef.current[idx] = el)}
                    type="text"
                    inputMode="numeric"
                    maxLength={1}
                    autoComplete={idx === 0 ? 'one-time-code' : 'off'}
                    aria-label={`Chiffre ${idx + 1} du code`}
                    value={digit}
                    onChange={(e) => handleChange(e, idx)}
                    onKeyDown={(e) => handleKeyDown(e, idx)}
                    onFocus={() => setActiveIndex(idx)}
                    className="w-full h-full text-center text-[22px] font-bold text-slate-900 bg-transparent outline-none select-none"
                  />
                </div>
              );
            })}
          </div>

          {/* Feedback alert if any */}
          {feedback && (
            <div
              role={feedbackType === 'error' ? 'alert' : 'status'}
              className={`mb-4 text-xs font-semibold px-3 py-2 rounded-lg border ${
                feedbackType === 'error'
                  ? 'text-rose-700 bg-rose-50 border-rose-200'
                  : 'text-emerald-700 bg-emerald-50 border-emerald-200'
              }`}
            >
              {feedback}
            </div>
          )}

          {/* Vérifier Button (Left Aligned as in screenshot) */}
          <div className="mb-6">
            <button
              type="submit"
              disabled={loading}
              className="bg-[#2563EB] hover:bg-[#1D4ED8] active:scale-[0.98] text-white text-[15px] font-medium px-6 py-2.5 rounded-lg shadow-sm transition inline-flex items-center justify-center cursor-pointer disabled:opacity-60"
            >
              {loading ? 'Vérification...' : 'Vérifier'}
            </button>
          </div>

          <div className="text-[14px] text-[#2563EB] flex flex-wrap items-center gap-1.5 font-normal">
            <button
              type="button"
              onClick={handleResend}
              disabled={timer > 0}
              className={`hover:underline cursor-pointer ${timer > 0 ? 'opacity-70 cursor-not-allowed text-slate-500' : 'text-[#2563EB]'}`}
            >
              Renvoyer le code {timer > 0 ? `(${timer}s)` : ''}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
