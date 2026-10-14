'use client'

import React, { useState, useMemo } from 'react'
import Link from 'next/link'
import LandingNav from '../LandingNav'
import LandingFooter from '../LandingFooter'

interface SectionItem {
  id: string
  number: string
  title: string
  summary?: string
  content: React.ReactNode
}

export default function PrivacyPage() {
  const [searchQuery, setSearchQuery] = useState('')
  const [copiedId, setCopiedId] = useState<string | null>(null)

  const effectiveDate = 'October 14, 2026'
  const lastUpdated = 'October 14, 2026'
  const dataController = 'PaymentExchange Ltd.'
  const registeredAddress = '128 City Road, London, EC1V 2NX, United Kingdom'
  const privacyEmail = 'privacy@paymentexchange.io'
  const supportEmail = 'support@paymentexchange.io'
  const websiteUrl = 'https://paymentexchange.io'

  const copyAnchor = (id: string) => {
    if (typeof window !== 'undefined') {
      const url = `${window.location.origin}/privacy#${id}`
      navigator.clipboard.writeText(url)
      setCopiedId(id)
      setTimeout(() => setCopiedId(null), 2000)
    }
  }

  const handlePrint = () => {
    if (typeof window !== 'undefined') {
      window.print()
    }
  }

  const sections: SectionItem[] = [
    {
      id: 'section-1',
      number: '1',
      title: 'Introduction',
      summary: 'Data protection commitments, scope, and applicability across platform touchpoints.',
      content: (
        <div className="space-y-4">
          <p>
            PaymentExchange (&ldquo;we,&rdquo; &ldquo;our,&rdquo; or &ldquo;us&rdquo;) respects your privacy and is committed
            to protecting personal information processed through our website (<a href={websiteUrl} className="text-emerald font-medium hover:underline">{websiteUrl}</a>),
            customer accounts, fiat exchange services, wallet features, cryptocurrency exchange integrations, and related services.
          </p>
          <p>
            This Privacy Policy explains what information we collect, why we collect it, how we use and share it, how long we retain it,
            and what rights you may have regarding your information.
          </p>
          <p className="text-muted text-sm">
            The policy applies to visitors, registered users, customers, and individuals who communicate with us.
            Our processing of personal information is subject to applicable data protection, financial-services, and other relevant laws.
          </p>
        </div>
      ),
    },
    {
      id: 'section-2',
      number: '2',
      title: 'Information We Collect',
      summary: '7 distinct data categories including identity, verification, transactions, and blockchain details.',
      content: (
        <div className="space-y-6">
          <p>
            Depending on the services you use and the legal requirements applicable to your transactions, we may collect the following categories of information:
          </p>

          <div className="space-y-5">
            {/* 2.1 */}
            <div className="p-4 rounded-xl border border-paper2 bg-white shadow-xs">
              <h4 className="font-display font-semibold text-base text-ink mb-2 flex items-center gap-2">
                <span className="text-xs font-mono px-2 py-0.5 bg-paper rounded border border-paper2 text-muted">2.1</span>
                Identity and Contact Information
              </h4>
              <p className="text-xs text-muted mb-3">This may include:</p>
              <ul className="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs sm:text-sm text-ink mb-3">
                {[
                  'Full name and date of birth.',
                  'Email address and telephone number.',
                  'Residential address and country of residence.',
                  'Government-issued identification details.',
                  'Proof-of-address documents.',
                  'Business registration and beneficial ownership information for business customers.',
                ].map((item, idx) => (
                  <li key={idx} className="flex items-start gap-2 p-2 rounded bg-paper/50">
                    <span className="text-gold font-mono">•</span>
                    <span>{item}</span>
                  </li>
                ))}
              </ul>
              <p className="text-xs text-muted">
                We collect these details when necessary for account creation, identity verification, compliance, security, or customer support.
              </p>
            </div>

            {/* 2.2 */}
            <div className="p-4 rounded-xl border border-paper2 bg-white shadow-xs">
              <h4 className="font-display font-semibold text-base text-ink mb-2 flex items-center gap-2">
                <span className="text-xs font-mono px-2 py-0.5 bg-paper rounded border border-paper2 text-muted">2.2</span>
                Verification and Compliance Information
              </h4>
              <p className="text-xs text-muted mb-2">Where required, we may collect:</p>
              <ul className="space-y-1.5 text-xs sm:text-sm text-ink mb-3 pl-1">
                {[
                  'Identity verification results.',
                  'Source-of-funds or source-of-wealth documentation.',
                  'Information about the purpose or nature of a transaction.',
                  'Information about transaction counterparties or beneficiaries.',
                  'Sanctions, politically exposed person (PEP), or adverse-media screening results.',
                  'Fraud and risk assessment indicators.',
                ].map((item, idx) => (
                  <li key={idx} className="flex items-start gap-2">
                    <span className="text-emerald font-bold">•</span>
                    <span>{item}</span>
                  </li>
                ))}
              </ul>
              <p className="text-xs text-muted">
                We will process these categories only where there is an applicable legal basis and a legitimate operational or compliance need.
              </p>
            </div>

            {/* 2.3 */}
            <div className="p-4 rounded-xl border border-paper2 bg-white shadow-xs">
              <h4 className="font-display font-semibold text-base text-ink mb-2 flex items-center gap-2">
                <span className="text-xs font-mono px-2 py-0.5 bg-paper rounded border border-paper2 text-muted">2.3</span>
                Financial and Transaction Information
              </h4>
              <p className="text-xs text-muted mb-2">We may collect and maintain:</p>
              <ul className="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs sm:text-sm text-ink mb-3">
                {[
                  'Fiat currency exchange requests and transaction records.',
                  'Payment references and settlement status.',
                  'Deposit and withdrawal records.',
                  'Currency pairs, amounts, fees, and exchange rates.',
                  'Wallet balances and account ledger entries, where applicable.',
                  'Payment method and financial institution details.',
                  'Refunds, disputes, and transaction investigations.',
                ].map((item, idx) => (
                  <li key={idx} className="flex items-start gap-2 p-2 rounded bg-paper/50">
                    <span className="text-gold font-mono">•</span>
                    <span>{item}</span>
                  </li>
                ))}
              </ul>
              <p className="text-xs text-muted leading-relaxed">
                Where a payment provider or bank handles your payment, we may receive transaction confirmations and other information necessary to process or reconcile the payment.
                We do not claim to collect complete bank card details unless our actual payment integration and processing arrangements require and support that collection.
              </p>
            </div>

            {/* 2.4 */}
            <div className="p-4 rounded-xl border border-paper2 bg-white shadow-xs">
              <h4 className="font-display font-semibold text-base text-ink mb-2 flex items-center gap-2">
                <span className="text-xs font-mono px-2 py-0.5 bg-paper rounded border border-paper2 text-muted">2.4</span>
                Cryptocurrency Information
              </h4>
              <p className="text-xs text-muted mb-2">Where cryptocurrency services are enabled, we may process:</p>
              <ul className="space-y-1.5 text-xs sm:text-sm text-ink mb-3 pl-1">
                {[
                  'Cryptocurrency wallet addresses.',
                  'Blockchain transaction identifiers (tx hashes).',
                  'Supported network and asset information (e.g. TRC20, ERC20, BEP20).',
                  'Deposit, withdrawal, and exchange records.',
                  'Blockchain screening results.',
                  'Information received from liquidity providers and blockchain analytics services.',
                ].map((item, idx) => (
                  <li key={idx} className="flex items-start gap-2">
                    <span className="text-gold font-mono">•</span>
                    <span>{item}</span>
                  </li>
                ))}
              </ul>
              <div className="p-3 bg-paper rounded-lg border border-paper2 text-xs text-muted">
                <strong>Public Ledger Notice:</strong> Public blockchain records may be visible to anyone and may remain accessible independently of our platform.
              </div>
            </div>

            {/* 2.5 */}
            <div className="p-4 rounded-xl border border-paper2 bg-white shadow-xs">
              <h4 className="font-display font-semibold text-base text-ink mb-2 flex items-center gap-2">
                <span className="text-xs font-mono px-2 py-0.5 bg-paper rounded border border-paper2 text-muted">2.5</span>
                Technical and Usage Information
              </h4>
              <p className="text-xs text-muted mb-2">When you access our website or services, we may collect:</p>
              <p className="text-xs sm:text-sm text-ink leading-relaxed mb-2">
                IP address, browser type and version, device and operating-system information, login timestamps and session records, pages viewed and interactions with the platform, security logs and error reports, cookie identifiers, and similar technical identifiers where applicable.
              </p>
              <p className="text-xs text-muted">
                We use this information for platform operation, troubleshooting, analytics where permitted, and security.
              </p>
            </div>

            {/* 2.6 */}
            <div className="p-4 rounded-xl border border-paper2 bg-white shadow-xs">
              <h4 className="font-display font-semibold text-base text-ink mb-2 flex items-center gap-2">
                <span className="text-xs font-mono px-2 py-0.5 bg-paper rounded border border-paper2 text-muted">2.6</span>
                Communications and Support Information
              </h4>
              <p className="text-sm text-muted">
                We may retain messages, support requests, complaint records, attachments, and relevant communications relating to your account or transactions.
              </p>
            </div>

            {/* 2.7 */}
            <div className="p-4 rounded-xl border border-paper2 bg-white shadow-xs">
              <h4 className="font-display font-semibold text-base text-ink mb-2 flex items-center gap-2">
                <span className="text-xs font-mono px-2 py-0.5 bg-paper rounded border border-paper2 text-muted">2.7</span>
                Information From Third Parties
              </h4>
              <p className="text-xs text-muted mb-2">Where lawful and necessary, we may receive information from:</p>
              <ul className="space-y-1.5 text-xs sm:text-sm text-ink mb-3 pl-1">
                {[
                  'Identity-verification and compliance providers.',
                  'Payment processors, banks, and settlement partners.',
                  'Cryptocurrency liquidity providers, including ChangeNOW and SimpleSwap where integrated.',
                  'Blockchain analytics and fraud-prevention services.',
                  'Public registers, sanctions lists, and other lawful verification sources.',
                ].map((item, idx) => (
                  <li key={idx} className="flex items-start gap-2">
                    <span className="text-emerald font-bold">•</span>
                    <span>{item}</span>
                  </li>
                ))}
              </ul>
              <p className="text-xs text-muted">
                Third-party information is handled in accordance with applicable law and the relevant contractual arrangements.
              </p>
            </div>
          </div>
        </div>
      ),
    },
    {
      id: 'section-3',
      number: '3',
      title: 'How We Use Personal Information',
      summary: '12 legitimate purposes including transaction execution, AML compliance, and fraud prevention.',
      content: (
        <div className="space-y-4">
          <p className="text-sm font-medium text-ink">We may use your information to:</p>
          <ul className="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs sm:text-sm text-ink">
            {[
              'Create and administer customer accounts.',
              'Process eligible exchange requests and payment transactions.',
              'Maintain transaction histories and account records.',
              'Verify identity and eligibility.',
              'Prevent fraud, money laundering, and prohibited transactions.',
              'Meet applicable legal, regulatory, tax, and recordkeeping obligations.',
              'Respond to questions, complaints, and refund requests.',
              'Maintain platform security and investigate suspicious activity.',
              'Monitor service performance and resolve technical problems.',
              'Communicate important account, security, or service updates.',
              'Improve our services using lawful operational analytics.',
              'Establish, exercise, or defend legal claims.',
            ].map((purpose, i) => (
              <li key={i} className="flex items-start gap-2 p-2.5 rounded bg-paper/60 border border-paper2">
                <span className="text-emerald font-bold">✓</span>
                <span>{purpose}</span>
              </li>
            ))}
          </ul>
          <p className="text-xs text-muted leading-relaxed">
            We will not use personal information for a materially different purpose without an appropriate legal basis and any notice or consent required by law.
          </p>
        </div>
      ),
    },
    {
      id: 'section-4',
      number: '4',
      title: 'Legal Bases for Processing',
      summary: 'Contractual performance, statutory obligations, legitimate interests, and user consent.',
      content: (
        <div className="space-y-4">
          <p>
            Depending on the applicable jurisdiction, we may process personal information on one or more of the following grounds:
          </p>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs sm:text-sm">
            <div className="p-3.5 rounded-lg border border-paper2 bg-white">
              <span className="font-semibold text-ink block mb-1 font-display">Contract</span>
              <p className="text-muted">To establish your account and provide the services you request.</p>
            </div>
            <div className="p-3.5 rounded-lg border border-paper2 bg-white">
              <span className="font-semibold text-ink block mb-1 font-display">Legal Obligation</span>
              <p className="text-muted">To comply with applicable financial, AML, sanctions, tax, or recordkeeping requirements.</p>
            </div>
            <div className="p-3.5 rounded-lg border border-paper2 bg-white">
              <span className="font-semibold text-ink block mb-1 font-display">Legitimate Interests</span>
              <p className="text-muted">To secure our platform, prevent fraud, investigate abuse, and maintain our business, where these interests are not overridden by your rights.</p>
            </div>
            <div className="p-3.5 rounded-lg border border-paper2 bg-white">
              <span className="font-semibold text-ink block mb-1 font-display">Consent</span>
              <p className="text-muted">Where consent is required, including certain optional marketing or cookie activities.</p>
            </div>
            <div className="p-3.5 rounded-lg border border-paper2 bg-white sm:col-span-2">
              <span className="font-semibold text-ink block mb-1 font-display">Legal Claims &amp; Public Interest</span>
              <p className="text-muted">Where processing is permitted or required for legal proceedings or other recognized legal purposes.</p>
            </div>
          </div>
          <p className="text-xs text-muted">
            The exact legal basis depends on the processing activity and the laws applicable to the responsible entity.
          </p>
        </div>
      ),
    },
    {
      id: 'section-5',
      number: '5',
      title: 'Cookies and Similar Technologies',
      summary: 'Essential authentication tokens, performance metrics, and preference storage.',
      content: (
        <div className="space-y-4">
          <p>We may use essential cookies or similar technologies to:</p>
          <ul className="grid grid-cols-2 gap-2 text-xs sm:text-sm text-ink pl-1">
            <li className="flex items-center gap-2">
              <span className="w-1.5 h-1.5 rounded-full bg-gold" />
              <span>Maintain login sessions.</span>
            </li>
            <li className="flex items-center gap-2">
              <span className="w-1.5 h-1.5 rounded-full bg-gold" />
              <span>Protect account security.</span>
            </li>
            <li className="flex items-center gap-2">
              <span className="w-1.5 h-1.5 rounded-full bg-gold" />
              <span>Remember necessary preferences.</span>
            </li>
            <li className="flex items-center gap-2">
              <span className="w-1.5 h-1.5 rounded-full bg-gold" />
              <span>Support core website functionality.</span>
            </li>
          </ul>
          <p className="text-sm text-muted">
            If we use optional analytics, advertising, or other non-essential tracking technologies, we will provide appropriate information and obtain consent where required.
          </p>
          <p className="text-xs text-muted">
            You may be able to manage cookies through your browser settings or our cookie-preference tool, if available. Disabling essential cookies may affect certain platform features.
          </p>
        </div>
      ),
    },
    {
      id: 'section-6',
      number: '6',
      title: 'How We Share Personal Information',
      summary: 'Selective disclosure to infrastructure vendors, payment gateways, and liquidity partners.',
      content: (
        <div className="space-y-5">
          <p className="text-sm text-ink font-medium">
            We do not make personal information available to every third party. We share it only where necessary, lawful, and appropriate.
          </p>

          <div className="space-y-4">
            <div className="p-4 rounded-xl border border-paper2 bg-white">
              <h4 className="font-semibold text-sm text-ink mb-1.5">6.1 Service Providers</h4>
              <p className="text-xs text-muted leading-relaxed mb-2">
                We may share relevant information with providers supporting cloud hosting and infrastructure, database, backup, and security services, identity verification and compliance screening, customer support and communications, payment processing and transaction monitoring, and technical maintenance.
              </p>
              <p className="text-[11px] text-muted font-mono">
                These providers process information on our behalf under strict contractual and legal safeguards.
              </p>
            </div>

            <div className="p-4 rounded-xl border border-paper2 bg-white">
              <h4 className="font-semibold text-sm text-ink mb-1.5">6.2 Banks and Payment Partners</h4>
              <p className="text-xs text-muted leading-relaxed">
                We may share transaction, identity, and payment information with banks, payment institutions, and settlement partners where necessary to execute, verify, reconcile, or investigate transactions.
              </p>
            </div>

            <div className="p-4 rounded-xl border border-paper2 bg-white">
              <h4 className="font-semibold text-sm text-ink mb-1.5">6.3 Cryptocurrency Liquidity Providers</h4>
              <p className="text-xs text-muted leading-relaxed mb-2">
                Where a transaction is routed through an integrated liquidity provider, we may share information needed to obtain a quote, execute the exchange, verify the transaction, or satisfy compliance requirements.
              </p>
              <p className="text-xs text-muted leading-relaxed">
                Depending on the integration, this may include transaction amounts, asset and network details, wallet addresses, transaction identifiers, and required customer information. The information shared depends on the specific provider, service, and transaction.
              </p>
            </div>

            <div className="p-4 rounded-xl border border-paper2 bg-white">
              <h4 className="font-semibold text-sm text-ink mb-1.5">6.4 Regulators and Law Enforcement</h4>
              <p className="text-xs text-muted leading-relaxed">
                We may disclose information to courts, regulators, law-enforcement agencies, tax authorities, or other competent authorities when required by law or when otherwise lawfully permitted.
              </p>
            </div>

            <div className="p-4 rounded-xl border border-paper2 bg-white">
              <h4 className="font-semibold text-sm text-ink mb-1.5">6.5 Business Transfers</h4>
              <p className="text-xs text-muted leading-relaxed">
                If our business is involved in a merger, acquisition, restructuring, financing, or asset transfer, relevant information may be disclosed to appropriate parties, subject to applicable privacy requirements.
              </p>
            </div>

            <div className="p-4 rounded-xl border border-paper2 bg-white">
              <h4 className="font-semibold text-sm text-ink mb-1.5">6.6 With Your Direction or Consent</h4>
              <p className="text-xs text-muted leading-relaxed">
                We may share information where you request or authorize us to do so, or where another lawful basis applies.
                We do not sell personal information to third parties in exchange for money unless the policy is explicitly updated to reflect a lawful practice and any required disclosures.
              </p>
            </div>
          </div>
        </div>
      ),
    },
    {
      id: 'section-7',
      number: '7',
      title: 'International Data Transfers',
      summary: 'Cross-border data flows, adequacy frameworks, and contractual safeguards.',
      content: (
        <div className="space-y-4">
          <p>
            PaymentExchange may work with service providers located in countries other than your country of residence.
            As a result, your information may be transferred internationally where necessary for the provision of services or compliance with legal obligations.
          </p>
          <div className="p-3.5 bg-paper rounded-lg border border-paper2 text-xs sm:text-sm text-ink">
            Where required by applicable law, we will use appropriate safeguards, which may include adequacy decisions, approved contractual protections, or other lawful transfer mechanisms.
          </div>
          <p className="text-xs text-muted">
            Information may also be disclosed to authorities in other jurisdictions when legally required. The countries in which our hosting, verification, payment, and liquidity providers process data will depend on the providers selected for the live service.
          </p>
        </div>
      ),
    },
    {
      id: 'section-8',
      number: '8',
      title: 'Data Retention',
      summary: 'Category-specific retention schedules for accounts, AML, and security logs.',
      content: (
        <div className="space-y-4">
          <p>
            We retain personal information only for as long as reasonably necessary for the purposes described in this Policy,
            including providing services, meeting legal obligations, resolving disputes, and preventing fraud.
          </p>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5 text-xs sm:text-sm">
            <div className="p-3 rounded bg-paper/70 border border-paper2">
              <span className="font-semibold text-ink block mb-0.5">Account Information</span>
              <span className="text-muted">While the account remains active and for an appropriate period afterward.</span>
            </div>
            <div className="p-3 rounded bg-paper/70 border border-paper2">
              <span className="font-semibold text-ink block mb-0.5">Transaction &amp; Financial Records</span>
              <span className="text-muted">For the period required by applicable financial, tax, AML, and recordkeeping laws.</span>
            </div>
            <div className="p-3 rounded bg-paper/70 border border-paper2">
              <span className="font-semibold text-ink block mb-0.5">Identity Verification Records</span>
              <span className="text-muted">For the period required by applicable law and compliance obligations.</span>
            </div>
            <div className="p-3 rounded bg-paper/70 border border-paper2">
              <span className="font-semibold text-ink block mb-0.5">Security Logs</span>
              <span className="text-muted">For a period appropriate to security monitoring and incident investigation.</span>
            </div>
            <div className="p-3 rounded bg-paper/70 border border-paper2 sm:col-span-2">
              <span className="font-semibold text-ink block mb-0.5">Support &amp; Complaint Records</span>
              <span className="text-muted">For a period appropriate to resolving issues and defending legal claims.</span>
            </div>
          </div>
          <p className="text-xs text-muted">
            When information is no longer required, we will delete it or anonymize it where reasonably practicable, unless retention remains legally necessary.
            We will establish specific retention schedules based on the actual legal entity, operating jurisdictions, and services provided.
          </p>
        </div>
      ),
    },
    {
      id: 'section-9',
      number: '9',
      title: 'Data Security',
      summary: 'Encryption, role-based controls, monitoring, and vulnerability response.',
      content: (
        <div className="space-y-4">
          <p>
            We use appropriate technical and organizational measures designed to protect personal information against unauthorized access, loss, alteration, disclosure, and misuse.
          </p>
          <ul className="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs sm:text-sm text-ink">
            {[
              'Access controls and role-based permissions.',
              'Encryption in transit and, where appropriate, at rest.',
              'Secure authentication and session management.',
              'Security monitoring and logging.',
              'Backups and recovery procedures.',
              'Restricted access to identity and transaction records.',
              'Vulnerability management and incident response procedures.',
            ].map((measure, idx) => (
              <li key={idx} className="flex items-center gap-2 p-2 rounded bg-paper/50">
                <span className="text-emerald font-bold">✓</span>
                <span>{measure}</span>
              </li>
            ))}
          </ul>
          <div className="p-3 bg-amber-50 rounded border border-amber-200 text-xs text-amber-900">
            <strong>Security Reminder:</strong> No internet-based system can be guaranteed completely secure. We will take reasonable steps to investigate and respond to security incidents in accordance with applicable legal requirements. Users should protect their credentials and report suspected account compromise promptly.
          </div>
        </div>
      ),
    },
    {
      id: 'section-10',
      number: '10',
      title: 'Your Privacy Rights',
      summary: 'Access, rectification, erasure, portability, and restriction procedures.',
      content: (
        <div className="space-y-4">
          <p>Depending on the laws applicable to you, you may have the right to:</p>
          <ul className="space-y-1.5 text-xs sm:text-sm text-ink pl-1">
            {[
              'Request access to your personal information.',
              'Correct inaccurate or incomplete information.',
              'Request deletion of information where legally available.',
              'Restrict or object to certain processing.',
              'Request a portable copy of certain information.',
              'Withdraw consent where processing relies on consent.',
              'Lodge a complaint with a competent data protection authority.',
            ].map((right, idx) => (
              <li key={idx} className="flex items-start gap-2">
                <span className="text-gold font-bold">•</span>
                <span>{right}</span>
              </li>
            ))}
          </ul>
          <p className="text-xs text-muted leading-relaxed">
            These rights are subject to applicable exceptions. For example, we may be required to retain transaction records or refuse immediate deletion where financial regulations, legal claims, or fraud investigations require continued processing.
          </p>
          <div className="p-3.5 bg-paper rounded-lg border border-paper2 text-xs">
            To exercise your rights, contact{' '}
            <a href={`mailto:${privacyEmail}`} className="text-emerald font-semibold hover:underline">
              {privacyEmail}
            </a>
            . We may need to verify your identity before responding.
          </div>
        </div>
      ),
    },
    {
      id: 'section-11',
      number: '11',
      title: 'Marketing Communications',
      summary: 'Essential operational alerts vs. optional opt-in commercial messages.',
      content: (
        <div className="space-y-4">
          <p>
            We may send essential service messages concerning account security, transaction status, policy changes, and other operational matters.
          </p>
          <p className="text-sm text-muted">
            We will send optional marketing communications only where permitted by law and, where required, with your consent.
          </p>
          <p className="text-xs text-muted">
            You may opt out of marketing communications through the unsubscribe mechanism or by contacting us. Opting out of marketing will not prevent essential transactional or security notifications.
          </p>
        </div>
      ),
    },
    {
      id: 'section-12',
      number: '12',
      title: "Children's Privacy",
      summary: 'Strict age eligibility standards and prohibition of minor accounts.',
      content: (
        <div className="space-y-4">
          <p>
            PaymentExchange is not intended for individuals who do not meet the minimum legal age and eligibility requirements for the relevant financial services.
          </p>
          <p className="text-sm text-muted">
            We do not knowingly collect children&apos;s personal information in violation of applicable law. If we discover that such information has been collected unlawfully, we will take appropriate steps to address it.
          </p>
        </div>
      ),
    },
    {
      id: 'section-13',
      number: '13',
      title: 'Third-Party Websites and Services',
      summary: 'Independent controllers, external payment gateways, and external policies.',
      content: (
        <div className="space-y-4">
          <p>Our website may contain links to third-party websites or services.</p>
          <p className="text-sm text-muted">
            Their privacy practices are governed by their own policies. We encourage you to review those policies before submitting information to them.
          </p>
          <p className="text-xs text-muted">
            This Policy does not independently govern information collected directly by an external provider acting as a separate data controller.
          </p>
        </div>
      ),
    },
    {
      id: 'section-14',
      number: '14',
      title: 'Automated Risk Assessment',
      summary: 'Algorithmic fraud detection, sanctions screening, and transaction flagging.',
      content: (
        <div className="space-y-4">
          <p>
            We or our service providers may use automated tools to detect fraud, assess transaction risk, identify suspicious patterns, or screen transactions.
          </p>
          <p className="text-sm text-muted">
            Where required by law, we will provide relevant information about significant automated decisions and applicable rights to request review or challenge a decision.
          </p>
          <p className="text-xs text-muted">
            Automated screening may result in a transaction being flagged for additional verification or review.
          </p>
        </div>
      ),
    },
    {
      id: 'section-15',
      number: '15',
      title: 'Changes to This Privacy Policy',
      summary: 'Periodic reviews, updated effective dates, and material change notifications.',
      content: (
        <div className="space-y-4">
          <p>
            We may update this Policy to reflect changes in our services, service providers, security measures, business structure, or legal obligations.
          </p>
          <p className="text-sm text-muted">
            The updated version will display a revised effective date. Where required, we will notify you of material changes or obtain consent before implementing them.
          </p>
        </div>
      ),
    },
    {
      id: 'section-16',
      number: '16',
      title: 'Contact Us',
      summary: 'Corporate contact credentials, DPO inquiries, and regulatory recourse.',
      content: (
        <div className="space-y-4">
          <p>For privacy questions, access requests, corrections, or complaints, contact:</p>
          <div className="p-5 rounded-xl border border-paper2 bg-white shadow-xs space-y-3 font-mono text-xs sm:text-sm">
            <div className="flex items-center gap-2 text-ink font-bold font-display text-base mb-2">
              <span>PaymentExchange</span>
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <span className="text-muted block text-[11px] uppercase">Legal Entity / Data Controller</span>
                <span className="text-ink font-semibold">{dataController}</span>
              </div>
              <div>
                <span className="text-muted block text-[11px] uppercase">Official Website</span>
                <a href={websiteUrl} className="text-emerald hover:underline">{websiteUrl}</a>
              </div>
              <div>
                <span className="text-muted block text-[11px] uppercase">Registered Address</span>
                <span className="text-ink">{registeredAddress}</span>
              </div>
              <div>
                <span className="text-muted block text-[11px] uppercase">Privacy Inquiries</span>
                <a href={`mailto:${privacyEmail}`} className="text-emerald hover:underline block">{privacyEmail}</a>
                <a href={`mailto:${supportEmail}`} className="text-emerald hover:underline block">{supportEmail}</a>
              </div>
            </div>
          </div>
          <p className="text-xs text-muted">
            Where applicable, you may also contact the competent data protection authority in your jurisdiction.
          </p>
          <div className="p-3.5 bg-gold/10 border border-gold/30 rounded-lg text-xs text-ink font-medium">
            Important: This Privacy Policy describes intended practices and must be reconciled with PaymentExchange&apos;s actual data flows, vendor contracts, security controls, and legal obligations before publication.
          </div>
        </div>
      ),
    },
  ]

  const filteredSections = useMemo(() => {
    if (!searchQuery.trim()) return sections
    const q = searchQuery.toLowerCase().trim()
    return sections.filter(
      s =>
        s.title.toLowerCase().includes(q) ||
        s.number.includes(q) ||
        (s.summary && s.summary.toLowerCase().includes(q))
    )
  }, [searchQuery, sections])

  return (
    <div className="min-h-screen bg-paper flex flex-col text-ink antialiased">
      {/* Header */}
      <LandingNav />

      {/* Hero / Header Section */}
      <section className="bg-ink text-paper py-14 lg:py-18 relative overflow-hidden border-b border-ink2">
        <div className="absolute inset-0 opacity-15 pointer-events-none bg-[radial-gradient(#C9A227_1px,transparent_1px)] [background-size:20px_20px]" />

        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 relative z-10">
          <div className="max-w-3xl">
            {/* Breadcrumb / Tag */}
            <div className="flex flex-wrap items-center gap-2 mb-4">
              <span className="stamp text-emerald border-emerald/40">DATA &amp; PRIVACY GOVERNANCE</span>
              <span className="text-paper/40 font-mono text-xs">•</span>
              <span className="text-paper/60 font-mono text-xs">GLOBAL COMPLIANCE</span>
            </div>

            <h1 className="font-display text-3xl sm:text-4xl lg:text-5xl font-bold tracking-tight text-white mb-4">
              Privacy Policy
            </h1>

            <p className="text-paper/70 text-base sm:text-lg leading-relaxed mb-6">
              Learn how PaymentExchange collects, safeguards, and handles your personal data, verification records, wallet interactions, and third-party liquidity provider integrations.
            </p>

            {/* Document Metadata Bar */}
            <div className="flex flex-wrap items-center gap-y-2 gap-x-6 text-xs font-mono text-paper/60 bg-ink2/60 backdrop-blur p-3.5 rounded-lg border border-paper/10">
              <div>
                <span className="text-paper/40">WEBSITE:</span>{' '}
                <a href={websiteUrl} target="_blank" rel="noopener noreferrer" className="text-gold hover:underline">
                  {websiteUrl}
                </a>
              </div>
              <div>
                <span className="text-paper/40">EFFECTIVE:</span> <span className="text-paper">{effectiveDate}</span>
              </div>
              <div>
                <span className="text-paper/40">LAST UPDATED:</span> <span className="text-paper">{lastUpdated}</span>
              </div>
              <div>
                <span className="text-paper/40">SECTIONS:</span> <span className="text-gold font-semibold">{sections.length}</span>
              </div>
            </div>
          </div>

          {/* Quick document actions */}
          <div className="mt-8 flex flex-wrap items-center justify-between gap-4 pt-6 border-t border-ink2">
            {/* Tab switch between Terms & Privacy */}
            <div className="inline-flex p-1 bg-ink2 rounded-lg border border-paper/10 text-xs font-medium">
              <Link
                href="/terms"
                className="text-paper/70 hover:text-white px-4 py-2 rounded-md transition-colors"
              >
                Terms &amp; Conditions
              </Link>
              <span className="bg-emerald text-white px-4 py-2 rounded-md font-semibold">
                Privacy Policy
              </span>
            </div>

            {/* Action buttons */}
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={handlePrint}
                className="inline-flex items-center gap-1.5 px-3 py-2 rounded-md bg-ink2 hover:bg-ink2/80 text-paper/80 hover:text-paper text-xs font-mono transition-colors border border-paper/10"
                title="Print this policy or save as PDF"
              >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                  <path d="M6 9V2h12v7M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2" />
                  <path d="M6 14h12v8H6z" />
                </svg>
                Print / PDF
              </button>
              <button
                type="button"
                onClick={() => copyAnchor('section-1')}
                className="inline-flex items-center gap-1.5 px-3 py-2 rounded-md bg-ink2 hover:bg-ink2/80 text-paper/80 hover:text-paper text-xs font-mono transition-colors border border-paper/10"
              >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                  <path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71" />
                  <path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71" />
                </svg>
                {copiedId === 'section-1' ? 'Copied link!' : 'Copy Link'}
              </button>
            </div>
          </div>
        </div>
      </section>

      {/* Main Content Layout */}
      <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12 flex-1 w-full">
        <div className="grid grid-cols-1 lg:grid-cols-12 gap-10">
          {/* Table of Contents Sticky Sidebar */}
          <aside className="lg:col-span-4 order-2 lg:order-1">
            <div className="sticky top-24 bg-white border border-paper2 rounded-2xl p-5 shadow-xs">
              <div className="flex items-center justify-between mb-3 pb-3 border-b border-paper2">
                <h3 className="font-display font-bold text-sm text-ink uppercase tracking-wider">
                  Table of Contents
                </h3>
                <span className="text-[11px] font-mono bg-paper px-2 py-0.5 rounded text-muted font-medium">
                  {sections.length} Sections
                </span>
              </div>

              {/* Search input */}
              <div className="relative mb-3">
                <input
                  type="text"
                  value={searchQuery}
                  onChange={e => setSearchQuery(e.target.value)}
                  placeholder="Filter sections..."
                  className="w-full bg-paper border border-paper2 rounded-lg px-3 py-2 text-xs text-ink outline-none focus:border-gold pr-8"
                />
                {searchQuery && (
                  <button
                    onClick={() => setSearchQuery('')}
                    className="absolute right-2.5 top-1/2 -translate-y-1/2 text-muted hover:text-ink text-xs"
                  >
                    ×
                  </button>
                )}
              </div>

              {/* Navigation list */}
              <nav className="max-h-[60vh] overflow-y-auto space-y-1 pr-1 text-xs">
                {filteredSections.map(s => (
                  <a
                    key={s.id}
                    href={`#${s.id}`}
                    className="flex items-center gap-2.5 px-2.5 py-2 rounded-lg hover:bg-paper transition-colors text-muted hover:text-ink group"
                  >
                    <span className="w-5 font-mono text-[11px] text-muted/60 group-hover:text-emerald shrink-0">
                      {s.number}.
                    </span>
                    <span className="truncate flex-1 font-medium">{s.title}</span>
                  </a>
                ))}
                {filteredSections.length === 0 && (
                  <p className="text-center py-4 text-xs text-muted">No sections matching &ldquo;{searchQuery}&rdquo;</p>
                )}
              </nav>

              {/* Support prompt */}
              <div className="mt-5 pt-4 border-t border-paper2 bg-paper/40 p-3 rounded-xl text-xs space-y-1.5">
                <p className="font-semibold text-ink">Have privacy inquiries?</p>
                <p className="text-muted text-[11px]">Contact our Data Protection Office directly.</p>
                <a
                  href={`mailto:${privacyEmail}`}
                  className="inline-flex items-center gap-1 text-emerald font-semibold text-[11px] hover:underline"
                >
                  {privacyEmail} →
                </a>
              </div>
            </div>
          </aside>

          {/* Section Content Column */}
          <main className="lg:col-span-8 order-1 lg:order-2 space-y-8">
            {/* Key Privacy Highlights Strip */}
            <div className="bg-white border border-paper2 rounded-2xl p-6 shadow-xs">
              <h2 className="font-display font-bold text-lg text-ink mb-3 flex items-center gap-2">
                <span className="w-2.5 h-2.5 rounded-full bg-emerald" />
                Privacy Safeguards at a Glance
              </h2>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs text-muted">
                <div className="p-3 bg-paper rounded-lg border border-paper2">
                  <span className="font-semibold text-ink block mb-1">No Data Brokering</span>
                  We do not sell personal information or exchange customer records for monetary compensation.
                </div>
                <div className="p-3 bg-paper rounded-lg border border-paper2">
                  <span className="font-semibold text-ink block mb-1">Encrypted Infrastructure</span>
                  Industry-standard encryption is enforced in transit and at rest across databases and services.
                </div>
                <div className="p-3 bg-paper rounded-lg border border-paper2">
                  <span className="font-semibold text-ink block mb-1">Regulatory Retention</span>
                  Records are stored in compliance with anti-money laundering (AML) and financial recordkeeping requirements.
                </div>
                <div className="p-3 bg-paper rounded-lg border border-paper2">
                  <span className="font-semibold text-ink block mb-1">Your Legal Rights</span>
                  You retain rights of access, rectification, objection, portability, and restriction under applicable laws.
                </div>
              </div>
            </div>

            {/* Rendered Sections */}
            {filteredSections.map(section => (
              <article
                key={section.id}
                id={section.id}
                className="bg-white border border-paper2 rounded-2xl p-6 sm:p-8 shadow-xs scroll-mt-24 transition-all hover:border-emerald/30"
              >
                {/* Section Header */}
                <div className="flex items-start justify-between gap-4 mb-4 pb-4 border-b border-paper2">
                  <div>
                    <div className="flex items-center gap-2 mb-1">
                      <span className="text-xs font-mono font-semibold px-2 py-0.5 rounded bg-emerald/15 text-emerald border border-emerald/30">
                        Section {section.number}
                      </span>
                      {section.summary && (
                        <span className="text-xs text-muted hidden sm:inline-block">
                          — {section.summary}
                        </span>
                      )}
                    </div>
                    <h2 className="font-display text-xl sm:text-2xl font-bold text-ink">
                      {section.title}
                    </h2>
                  </div>

                  {/* Copy Link to section */}
                  <button
                    type="button"
                    onClick={() => copyAnchor(section.id)}
                    className="p-2 rounded-lg text-muted hover:text-ink hover:bg-paper transition-colors shrink-0"
                    title="Copy direct link to this section"
                    aria-label={`Copy link to section ${section.number}`}
                  >
                    {copiedId === section.id ? (
                      <span className="text-xs text-emerald font-mono font-semibold">Copied!</span>
                    ) : (
                      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                        <path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71" />
                        <path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71" />
                      </svg>
                    )}
                  </button>
                </div>

                {/* Section Body */}
                <div className="text-sm sm:text-base leading-relaxed text-ink/90">
                  {section.content}
                </div>
              </article>
            ))}

            {/* End of Document Confirmation */}
            <div className="bg-ink text-paper rounded-2xl p-8 text-center space-y-4">
              <span className="stamp text-emerald border-emerald/40">COMPLIANCE ASSURANCE</span>
              <h3 className="font-display text-2xl font-bold text-white">
                Committed to Data Transparency &amp; Protection
              </h3>
              <p className="text-paper/70 text-sm max-w-xl mx-auto leading-relaxed">
                For questions regarding data processing or to submit an access, correction, or deletion request, contact our Privacy Team.
              </p>
              <div className="flex flex-wrap items-center justify-center gap-3 pt-2">
                <a
                  href={`mailto:${privacyEmail}`}
                  className="inline-flex items-center gap-2 bg-emerald text-white font-semibold px-5 py-2.5 rounded-lg hover:opacity-90 text-sm"
                >
                  Email Privacy Team ({privacyEmail})
                </a>
                <Link
                  href="/terms"
                  className="inline-flex items-center gap-2 border border-paper/20 text-paper font-medium px-5 py-2.5 rounded-lg hover:bg-ink2 text-sm"
                >
                  View Terms &amp; Conditions
                </Link>
              </div>
            </div>
          </main>
        </div>
      </div>

      {/* Footer */}
      <LandingFooter />
    </div>
  )
}
