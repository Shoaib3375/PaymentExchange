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

export default function TermsPage() {
  const [searchQuery, setSearchQuery] = useState('')
  const [copiedId, setCopiedId] = useState<string | null>(null)

  const effectiveDate = 'October 14, 2026'
  const lastUpdated = 'October 14, 2026'
  const legalEntity = 'PaymentExchange Ltd.'
  const registeredAddress = '128 City Road, London, EC1V 2NX, United Kingdom'
  const supportEmail = 'support@paymentexchange.io'
  const legalEmail = 'legal@paymentexchange.io'
  const websiteUrl = 'https://paymentexchange.io'

  const copyAnchor = (id: string) => {
    if (typeof window !== 'undefined') {
      const url = `${window.location.origin}/terms#${id}`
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
      summary: 'Binding agreement governing platform access and service terms.',
      content: (
        <div className="space-y-4">
          <p>
            These Terms &amp; Conditions (&ldquo;Terms&rdquo;) govern your access to and use of PaymentExchange
            (&ldquo;PaymentExchange,&rdquo; &ldquo;we,&rdquo; &ldquo;our,&rdquo; or &ldquo;us&rdquo;), including our
            website (<a href={websiteUrl} className="text-emerald font-medium hover:underline">{websiteUrl}</a>),
            accounts, exchange services, wallet features, transaction interfaces, and related services.
          </p>
          <p>
            PaymentExchange is intended to provide access to eligible fiat currency exchange services and, where available,
            cryptocurrency exchange services through third-party liquidity providers.
          </p>
          <div className="bg-paper border-l-4 border-gold p-4 rounded-r-lg text-ink font-medium">
            By creating an account, accessing our services, or submitting a transaction, you agree to these Terms and our Privacy Policy.
            If you do not agree, you must not use our services.
          </div>
        </div>
      ),
    },
    {
      id: 'section-2',
      number: '2',
      title: 'Eligibility and Restricted Users',
      summary: 'Criteria required to register and use PaymentExchange services.',
      content: (
        <div className="space-y-4">
          <p>You may use PaymentExchange only if:</p>
          <ul className="grid grid-cols-1 sm:grid-cols-2 gap-2.5 my-3">
            {[
              'You are legally capable of entering into a binding agreement.',
              'You meet the minimum age requirements applicable to your location.',
              'Your use of the services is lawful in your country of residence.',
              'You provide accurate and complete information when requested.',
              'You are not subject to applicable sanctions or other legal restrictions that prohibit the transaction.',
            ].map((item, idx) => (
              <li key={idx} className="flex items-start gap-2.5 p-3 rounded-lg bg-paper/60 border border-paper2 text-xs sm:text-sm text-ink">
                <span className="w-5 h-5 rounded-full bg-emerald/10 text-emerald flex items-center justify-center font-bold text-xs shrink-0 mt-0.5">✓</span>
                <span>{item}</span>
              </li>
            ))}
          </ul>
          <p className="text-muted text-sm">
            We may restrict or refuse access where required by law, our licensing arrangements, banking partners, liquidity providers, or risk controls.
          </p>
          <div className="p-3.5 rounded-lg bg-brick/10 border border-brick/20 text-xs sm:text-sm text-brick font-medium">
            Services may not be available in every country. Access to the website does not mean that our services are legally available in your jurisdiction.
          </div>
        </div>
      ),
    },
    {
      id: 'section-3',
      number: '3',
      title: 'Nature of Our Services',
      summary: 'Fiat exchange, wallet balance representations, and third-party liquidity.',
      content: (
        <div className="space-y-6">
          <p>Subject to availability, authorization, and applicable law, PaymentExchange may provide:</p>

          <div className="space-y-5">
            <div className="p-4 rounded-xl border border-paper2 bg-white shadow-xs">
              <h4 className="font-display font-semibold text-base text-ink mb-2 flex items-center gap-2">
                <span className="text-xs font-mono px-2 py-0.5 bg-paper rounded border border-paper2 text-muted">3.1</span>
                Fiat Currency Exchange
              </h4>
              <p className="text-sm text-muted leading-relaxed">
                We may facilitate exchanges between supported fiat currencies, subject to available liquidity, transaction limits,
                settlement arrangements, and applicable verification requirements. Supported currencies, rates, limits, and settlement
                methods will be displayed where available.
              </p>
            </div>

            <div className="p-4 rounded-xl border border-paper2 bg-white shadow-xs">
              <h4 className="font-display font-semibold text-base text-ink mb-2 flex items-center gap-2">
                <span className="text-xs font-mono px-2 py-0.5 bg-paper rounded border border-paper2 text-muted">3.2</span>
                Wallet and Account Services
              </h4>
              <p className="text-sm text-muted leading-relaxed mb-2">
                We may provide customer accounts, transaction records, and wallet-related functionality.
              </p>
              <div className="p-3 bg-amber-500/10 border border-amber-500/20 rounded-lg text-xs text-amber-900 leading-relaxed">
                <strong>Important Disclosure:</strong> The legal and operational nature of each wallet or balance depends on the specific service offered.
                A displayed balance does not, by itself, establish that funds are held in a bank account, are covered by deposit insurance,
                or are protected under a particular safeguarding regime. Before using a wallet or balance service, review the applicable service
                description and any additional terms.
              </div>
            </div>

            <div className="p-4 rounded-xl border border-paper2 bg-white shadow-xs">
              <h4 className="font-display font-semibold text-base text-ink mb-2 flex items-center gap-2">
                <span className="text-xs font-mono px-2 py-0.5 bg-paper rounded border border-paper2 text-muted">3.3</span>
                Third-Party Cryptocurrency Exchange Services
              </h4>
              <p className="text-sm text-muted leading-relaxed mb-2">
                Certain cryptocurrency exchanges may be quoted, routed, or processed through third-party liquidity providers, including{' '}
                <strong className="text-ink">ChangeNOW</strong> and <strong className="text-ink">SimpleSwap</strong>, where a valid commercial agreement
                and the relevant integration permit.
              </p>
              <p className="text-sm text-muted leading-relaxed">
                These providers may determine available assets, network support, exchange rates, transaction limits, processing requirements,
                and settlement conditions. Third-party services may be subject to separate terms and privacy policies. PaymentExchange does not
                guarantee that any third-party route will remain available.
              </p>
            </div>

            <div className="p-4 rounded-xl border border-paper2 bg-white shadow-xs">
              <h4 className="font-display font-semibold text-base text-ink mb-2 flex items-center gap-2">
                <span className="text-xs font-mono px-2 py-0.5 bg-paper rounded border border-paper2 text-muted">3.4</span>
                Local Currency and Payment Methods
              </h4>
              <p className="text-sm text-muted leading-relaxed">
                Local currency exchange, bank transfers, mobile financial services, and other payment methods are available only where explicitly enabled
                and lawfully supported. The availability of a currency or payment method on the website does not constitute a guarantee of settlement.
              </p>
            </div>
          </div>
        </div>
      ),
    },
    {
      id: 'section-4',
      number: '4',
      title: 'Accounts and Security',
      summary: 'Credentials, security protocols, and account transfer prohibitions.',
      content: (
        <div className="space-y-4">
          <p>You are responsible for:</p>
          <ul className="space-y-2 text-sm text-ink pl-1">
            {[
              'Maintaining the confidentiality of your login credentials and authentication methods.',
              'Providing accurate account information and keeping it updated.',
              'Notifying us promptly of suspected unauthorized access.',
              'Ensuring that your account is not used for unlawful purposes.',
              'Reviewing your transaction details before confirmation.',
            ].map((resp, i) => (
              <li key={i} className="flex items-center gap-2">
                <span className="w-1.5 h-1.5 rounded-full bg-gold shrink-0" />
                <span>{resp}</span>
              </li>
            ))}
          </ul>
          <p className="text-sm text-muted">
            You must not share, sell, rent, or transfer your account to another person without our written permission.
          </p>
          <p className="text-sm text-muted">
            We may suspend access when reasonably necessary to investigate suspected fraud, account compromise, legal violations, or security incidents.
          </p>
        </div>
      ),
    },
    {
      id: 'section-5',
      number: '5',
      title: 'Identity Verification and Compliance',
      summary: 'AML/CFT, KYC documentation, and compliance obligations.',
      content: (
        <div className="space-y-4">
          <p>
            Our authorized service partners or we may request identity documents, proof of address, source-of-funds information,
            source-of-wealth information, beneficiary details, or other information required for compliance or risk assessment.
          </p>
          <p className="text-sm text-muted">
            Verification requirements may depend on transaction value, payment method, destination, risk indicators, applicable law,
            and partner requirements.
          </p>
          <div className="p-3.5 bg-paper border border-paper2 rounded-lg text-sm text-ink space-y-2">
            <p>
              We may delay, reject, restrict, or suspend transactions when verification is incomplete or when required by law or our compliance obligations.
            </p>
            <p className="text-muted text-xs">
              Where legally permitted, we may request additional information before releasing a transaction or balance. We will not promise that all transactions can be processed without identity verification.
            </p>
          </div>
        </div>
      ),
    },
    {
      id: 'section-6',
      number: '6',
      title: 'Exchange Rates, Fees, and Quotes',
      summary: 'Rate calculation, market volatility, network fees, and binding limits.',
      content: (
        <div className="space-y-4">
          <p>
            Exchange rates may change because of market movements, liquidity conditions, network fees, provider pricing, and settlement costs.
          </p>
          <p className="font-medium text-sm text-ink">Before confirming a transaction, you should review the applicable:</p>
          <ul className="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs sm:text-sm">
            {[
              'Exchange rate and quote validity period.',
              'Amount to be paid and expected amount to be received.',
              'Service fees, network fees, and third-party charges.',
              'Minimum and maximum transaction limits.',
              'Estimated processing time and applicable conditions.',
            ].map((item, idx) => (
              <li key={idx} className="p-2.5 rounded bg-paper/70 border border-paper2 flex items-center gap-2">
                <span className="text-gold font-mono text-xs">0{idx + 1}</span>
                <span>{item}</span>
              </li>
            ))}
          </ul>
          <p className="text-sm text-muted">
            A quote is binding only to the extent stated in the transaction confirmation and applicable service terms.
          </p>
          <p className="text-sm text-muted">
            If a quote expires, liquidity becomes unavailable, or a transaction cannot be executed at the quoted rate, we may request your
            confirmation of a revised quote or cancel the transaction in accordance with the applicable service terms and law. We will not represent
            a quoted rate as guaranteed where it is subject to third-party execution or market changes.
          </p>
        </div>
      ),
    },
    {
      id: 'section-7',
      number: '7',
      title: 'Transaction Processing',
      summary: 'Order lifecycles, execution confirmation, and potential delay factors.',
      content: (
        <div className="space-y-4">
          <p>
            Each transaction may have a status such as <span className="font-mono text-xs bg-paper px-2 py-0.5 rounded border border-paper2">pending</span>,{' '}
            <span className="font-mono text-xs bg-paper px-2 py-0.5 rounded border border-paper2">awaiting payment</span>,{' '}
            <span className="font-mono text-xs bg-paper px-2 py-0.5 rounded border border-paper2">processing</span>,{' '}
            <span className="font-mono text-xs bg-paper px-2 py-0.5 rounded border border-paper2">completed</span>,{' '}
            <span className="font-mono text-xs bg-paper px-2 py-0.5 rounded border border-paper2">failed</span>,{' '}
            <span className="font-mono text-xs bg-paper px-2 py-0.5 rounded border border-paper2">rejected</span>,{' '}
            <span className="font-mono text-xs bg-paper px-2 py-0.5 rounded border border-paper2">under review</span>, or{' '}
            <span className="font-mono text-xs bg-paper px-2 py-0.5 rounded border border-paper2">refunded</span>.
          </p>
          <p className="text-sm text-muted">
            A transaction is considered completed when the relevant service&apos;s completion criteria have been satisfied and the status is confirmed
            through our system or the applicable provider. Processing times are estimates unless expressly guaranteed in writing.
          </p>
          <div>
            <p className="text-xs uppercase font-mono tracking-wider text-muted mb-2 font-semibold">Transactions may be delayed because of:</p>
            <ul className="space-y-1.5 text-xs sm:text-sm text-ink pl-1">
              {[
                'Banking or payment-network processing.',
                'Liquidity-provider delays or outages.',
                'Blockchain congestion or network confirmations.',
                'Incorrect recipient details or payment references.',
                'Identity verification or compliance reviews.',
                'Technical failures, maintenance, or events outside our reasonable control.',
              ].map((reason, i) => (
                <li key={i} className="flex items-start gap-2">
                  <span className="text-muted font-mono">•</span>
                  <span>{reason}</span>
                </li>
              ))}
            </ul>
          </div>
          <p className="text-xs text-muted">
            We will make reasonable efforts to provide status information and investigate reported problems.
          </p>
        </div>
      ),
    },
    {
      id: 'section-8',
      number: '8',
      title: 'Cryptocurrency and Blockchain Transactions',
      summary: 'Network verifications, transfer irreversibility, and asset protection.',
      content: (
        <div className="space-y-4">
          <div className="p-4 rounded-xl bg-brick/5 border border-brick/20 space-y-3">
            <div className="flex items-center gap-2 text-brick font-semibold text-sm">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0zM12 9v4m0 4h.01"/></svg>
              Cryptocurrency &amp; On-Chain Transfer Risk Notice
            </div>
            <ul className="space-y-2 text-xs sm:text-sm text-ink">
              <li className="flex items-start gap-2">
                <span className="text-brick font-bold">•</span>
                <span><strong>Irreversibility:</strong> You must verify the asset, blockchain network, destination address, and transaction amount before confirming a transfer. Transactions sent to an incorrect address or incompatible network may be irreversible.</span>
              </li>
              <li className="flex items-start gap-2">
                <span className="text-brick font-bold">•</span>
                <span><strong>Network Confirmations:</strong> Blockchain confirmations and processing times depend on the relevant network. Network congestion and protocol fees may affect execution.</span>
              </li>
              <li className="flex items-start gap-2">
                <span className="text-brick font-bold">•</span>
                <span><strong>Market Volatility:</strong> Asset prices may fluctuate significantly during transaction broadcast and confirmation.</span>
              </li>
              <li className="flex items-start gap-2">
                <span className="text-brick font-bold">•</span>
                <span><strong>Third-Party Feeds:</strong> A displayed transaction status may depend on information supplied by a third-party provider or blockchain network.</span>
              </li>
            </ul>
          </div>
          <p className="text-sm text-muted">
            We cannot guarantee the recovery of assets sent to an incorrect address or unsupported network.
            Recovery assistance, where technically possible, may incur a fee and is not guaranteed.
          </p>
        </div>
      ),
    },
    {
      id: 'section-9',
      number: '9',
      title: 'Customer Funds and Custody',
      summary: 'Safeguarding disclosures, partner arrangements, and deposit caveats.',
      content: (
        <div className="space-y-4">
          <p>
            The custody arrangement for each service must be disclosed in the relevant service description.
          </p>
          <p className="text-sm text-muted leading-relaxed">
            Depending on the service, funds or digital assets may be held or processed by PaymentExchange, a regulated partner,
            a payment institution, a bank, a liquidity provider, or another authorized service provider.
          </p>
          <div className="p-3.5 bg-paper border border-paper2 rounded-lg text-xs sm:text-sm text-ink">
            <strong>No Bank Deposit Insurance:</strong> Nothing in these Terms should be interpreted as a promise of bank deposit insurance,
            guaranteed asset segregation, or insolvency protection unless the relevant protection actually applies and is disclosed to you.
          </div>
          <p className="text-xs text-muted">
            We will identify the applicable arrangement before launching any service for which custody or safeguarding disclosures are legally required.
          </p>
        </div>
      ),
    },
    {
      id: 'section-10',
      number: '10',
      title: 'Cancellations, Failed Transactions, and Refunds',
      summary: 'Refund mechanics, statutory consumer protections, and irreversible states.',
      content: (
        <div className="space-y-4">
          <p>
            Cancellation and refund eligibility depends on the transaction type, its processing stage, applicable law, and the terms of any relevant service provider.
          </p>
          <div className="p-3 bg-amber-50 rounded border border-amber-200 text-xs sm:text-sm text-amber-900 font-medium">
            A transaction may not be cancellable after payment execution, blockchain broadcast, or irreversible settlement.
          </div>
          <p className="text-sm font-semibold text-ink">Where a transaction fails or is cancelled and a refund is due:</p>
          <ul className="space-y-2 text-xs sm:text-sm text-muted pl-2">
            <li className="flex items-start gap-2">
              <span className="text-gold font-bold">•</span>
              <span>We will determine the amount refundable under the applicable transaction terms and law.</span>
            </li>
            <li className="flex items-start gap-2">
              <span className="text-gold font-bold">•</span>
              <span>Fees may be deducted only where contractually permitted and legally lawful.</span>
            </li>
            <li className="flex items-start gap-2">
              <span className="text-gold font-bold">•</span>
              <span>Refunds may be subject to verification and compliance checks.</span>
            </li>
            <li className="flex items-start gap-2">
              <span className="text-gold font-bold">•</span>
              <span>Refunds will normally be returned through the original payment method or another verified method where permitted.</span>
            </li>
            <li className="flex items-start gap-2">
              <span className="text-gold font-bold">•</span>
              <span>Processing times may depend on the relevant bank, payment provider, or blockchain network.</span>
            </li>
          </ul>
          <p className="text-xs text-muted">
            We will communicate applicable refund conditions before the transaction is confirmed wherever required.
            Nothing in these Terms removes a consumer&apos;s mandatory statutory refund or cancellation rights.
          </p>
        </div>
      ),
    },
    {
      id: 'section-11',
      number: '11',
      title: 'Prohibited Activities',
      summary: 'AML/CFT violations, fraud, illicit trade, and abusive platform behaviors.',
      content: (
        <div className="space-y-4">
          <p className="font-medium text-ink">You must not use PaymentExchange to:</p>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs sm:text-sm">
            {[
              'Launder money or finance terrorism.',
              'Evade sanctions or applicable financial restrictions.',
              'Commit fraud, impersonation, theft, or payment abuse.',
              'Process proceeds of crime.',
              'Facilitate illegal gambling, prohibited trade, or unlawful financial activity.',
              'Use stolen payment instruments or unauthorized accounts.',
              'Manipulate exchange quotes or exploit technical vulnerabilities.',
              'Circumvent verification, transaction limits, or geographic restrictions.',
              'Interfere with our systems, compromise accounts, or disrupt our services.',
            ].map((act, i) => (
              <div key={i} className="p-2.5 rounded-lg bg-brick/5 border border-brick/15 flex items-start gap-2 text-ink">
                <span className="text-brick font-bold shrink-0">✕</span>
                <span>{act}</span>
              </div>
            ))}
          </div>
          <p className="text-xs text-muted leading-relaxed">
            We may reject transactions, restrict accounts, preserve relevant records, or report activity to competent authorities
            when legally required or otherwise lawfully permitted.
          </p>
        </div>
      ),
    },
    {
      id: 'section-12',
      number: '12',
      title: 'Suspensions and Account Restrictions',
      summary: 'Precautionary lockouts, investigation procedures, and fund treatments.',
      content: (
        <div className="space-y-4">
          <p>
            We may suspend or restrict an account or transaction where reasonably necessary for security, fraud prevention, compliance,
            service-provider requirements, or legal obligations.
          </p>
          <p className="text-sm text-muted">
            Where permitted, we will provide an explanation and instructions for resolving the issue. We may be unable to disclose certain
            details if doing so would violate the law, compromise an investigation, or undermine security controls.
          </p>
          <p className="text-sm text-muted">
            Any retained or restricted funds will be handled in accordance with applicable law and the terms governing the relevant service.
          </p>
        </div>
      ),
    },
    {
      id: 'section-13',
      number: '13',
      title: 'Third-Party Services',
      summary: 'Ecosystem partners, payment gateways, and liquidity provider terms.',
      content: (
        <div className="space-y-4">
          <p>
            PaymentExchange may rely on banks, payment processors, identity-verification providers, blockchain networks, cloud providers,
            and cryptocurrency liquidity providers.
          </p>
          <p className="text-sm text-muted leading-relaxed">
            We are not responsible for independently operated third-party websites or systems to the extent permitted by law.
            However, nothing in these Terms excludes any responsibility that we retain under applicable law or our own contractual commitments.
          </p>
          <p className="text-xs font-mono bg-paper p-2.5 rounded border border-paper2 text-ink">
            Your use of an external provider may be governed by that provider&apos;s own terms and privacy policy.
          </p>
        </div>
      ),
    },
    {
      id: 'section-14',
      number: '14',
      title: 'Service Availability and Changes',
      summary: 'Maintenance, feature modifications, and no-guarantee uptime.',
      content: (
        <div className="space-y-4">
          <p>
            We may update, suspend, or discontinue a service for maintenance, security, compliance, commercial, or technical reasons.
          </p>
          <p className="text-sm text-muted">
            We will take reasonable steps to communicate material changes where appropriate and legally required.
          </p>
          <p className="text-sm text-muted font-medium">
            We do not guarantee uninterrupted availability, error-free operation, or continuous liquidity.
          </p>
        </div>
      ),
    },
    {
      id: 'section-15',
      number: '15',
      title: 'Intellectual Property and Acceptable Use',
      summary: 'Copyrights, software trademarks, reverse-engineering restrictions.',
      content: (
        <div className="space-y-4">
          <p>
            PaymentExchange and its original software, branding, design, and content are protected by applicable intellectual-property laws.
          </p>
          <p className="text-sm text-muted">
            You may use the platform only for lawful personal or authorized business purposes.
          </p>
          <p className="text-sm text-brick font-medium">
            You must not copy, resell, reverse engineer, scrape, or misuse the platform except where permitted by law or expressly authorized by us.
          </p>
        </div>
      ),
    },
    {
      id: 'section-16',
      number: '16',
      title: 'Liability',
      summary: 'Force majeure exclusions, legal boundaries, and non-excludable duties.',
      content: (
        <div className="space-y-4">
          <p>
            To the extent permitted by applicable law, PaymentExchange is not responsible for losses caused by circumstances outside our
            reasonable control, including third-party outages, blockchain failures, market movements, or incorrect information supplied by a user.
          </p>
          <div className="p-3.5 bg-paper border border-paper2 rounded-lg text-sm text-ink leading-relaxed">
            Nothing in these Terms excludes or limits liability for fraud, wilful misconduct, gross negligence where such limitation is prohibited,
            or any other liability that cannot lawfully be excluded or limited.
          </div>
          <p className="text-xs text-muted">
            Any lawful limitation of liability, including any monetary cap, must be specified in the final version of these Terms and reviewed under the governing law.
          </p>
        </div>
      ),
    },
    {
      id: 'section-17',
      number: '17',
      title: 'Indemnity',
      summary: 'User liability for material breach, unlawful activity, and direct losses.',
      content: (
        <div className="space-y-4">
          <p>
            To the extent permitted by law, you may be responsible for reasonable losses, claims, or costs arising directly from your fraud,
            unlawful activity, or material breach of these Terms.
          </p>
          <p className="text-sm text-muted">
            This provision does not require you to indemnify us for our own unlawful conduct or liabilities that cannot legally be transferred to you.
          </p>
        </div>
      ),
    },
    {
      id: 'section-18',
      number: '18',
      title: 'Privacy and Personal Data',
      summary: 'Incorporation of Privacy Policy into these terms.',
      content: (
        <div className="space-y-4">
          <p>
            Our collection and use of personal information are explained in our{' '}
            <Link href="/privacy" className="text-emerald font-semibold hover:underline">
              Privacy Policy
            </Link>
            , which forms part of these Terms.
          </p>
          <p className="text-sm text-muted">
            By using PaymentExchange, you acknowledge that your information may be processed as described in that policy and as otherwise permitted by applicable law.
          </p>
        </div>
      ),
    },
    {
      id: 'section-19',
      number: '19',
      title: 'Complaints and Disputes',
      summary: 'Complaint resolution steps, dispute escalation, and consumer rules.',
      content: (
        <div className="space-y-4">
          <p>
            If you experience a problem, contact us at{' '}
            <a href={`mailto:${supportEmail}`} className="text-emerald font-medium hover:underline">
              {supportEmail}
            </a>{' '}
            or{' '}
            <a href={`mailto:${legalEmail}`} className="text-emerald font-medium hover:underline">
              {legalEmail}
            </a>{' '}
            and include your transaction reference, the nature of the issue, and relevant supporting information.
          </p>
          <p className="text-sm text-muted">
            We will review complaints under our internal complaint-handling procedure and any mandatory rules applicable to the service.
          </p>
          <p className="text-sm text-muted">
            If a dispute cannot be resolved informally, it will be handled through the courts, arbitration, or another lawful procedure
            specified in the final governing-law clause, subject to any mandatory consumer protections.
          </p>
        </div>
      ),
    },
    {
      id: 'section-20',
      number: '20',
      title: 'Governing Law',
      summary: 'Jurisdiction framework and statutory consumer protections.',
      content: (
        <div className="space-y-4">
          <p>
            These Terms are governed by the laws of England and Wales / [Applicable Jurisdiction], subject to mandatory laws and consumer protections that apply to you.
          </p>
          <p className="text-sm text-muted">
            The competent courts or dispute-resolution forum are the competent courts of London, England / [Insert Applicable Courts or Forum], to the extent legally permissible.
          </p>
          <div className="text-xs text-muted font-mono bg-paper p-3 rounded border border-paper2">
            Note: This section must be completed only after the operating entity and launch jurisdiction have been confirmed.
          </div>
        </div>
      ),
    },
    {
      id: 'section-21',
      number: '21',
      title: 'Changes to These Terms',
      summary: 'Policy updates, revision notices, and continued platform use.',
      content: (
        <div className="space-y-4">
          <p>
            We may update these Terms to reflect changes in our services, technology, partners, legal obligations, or business operations.
          </p>
          <p className="text-sm text-muted">
            The revised version will display an updated effective date. Where required, we will provide notice or obtain renewed consent.
          </p>
          <p className="text-sm text-muted">
            Continued use after the effective date does not override any consent or notice requirements imposed by law.
          </p>
        </div>
      ),
    },
    {
      id: 'section-22',
      number: '22',
      title: 'Contact Information',
      summary: 'Corporate identity, registered office, and legal inquiries.',
      content: (
        <div className="space-y-4">
          <div className="p-5 rounded-xl border border-paper2 bg-white shadow-xs space-y-3 font-mono text-xs sm:text-sm">
            <div className="flex items-center gap-2 text-ink font-bold font-display text-base mb-2">
              <span>PaymentExchange</span>
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <span className="text-muted block text-[11px] uppercase">Legal Entity</span>
                <span className="text-ink font-semibold">{legalEntity}</span>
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
                <span className="text-muted block text-[11px] uppercase">Support &amp; Inquiries</span>
                <a href={`mailto:${supportEmail}`} className="text-emerald hover:underline block">{supportEmail}</a>
                <a href={`mailto:${legalEmail}`} className="text-emerald hover:underline block">{legalEmail}</a>
              </div>
            </div>
          </div>
          <div className="p-3.5 bg-gold/10 border border-gold/30 rounded-lg text-xs text-ink font-medium">
            Important: These Terms apply only to services actually offered by the operating entity and must be finalized before public launch.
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
              <span className="stamp text-gold border-gold/40">LEGAL AGREEMENT</span>
              <span className="text-paper/40 font-mono text-xs">•</span>
              <span className="text-paper/60 font-mono text-xs">VERSION 2.4</span>
            </div>

            <h1 className="font-display text-3xl sm:text-4xl lg:text-5xl font-bold tracking-tight text-white mb-4">
              Terms &amp; Conditions
            </h1>

            <p className="text-paper/70 text-base sm:text-lg leading-relaxed mb-6">
              Please review these terms carefully. They establish the legal framework governing your use of the PaymentExchange platform, services, rates, custody, and dispute resolution.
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
              <span className="bg-gold text-ink px-4 py-2 rounded-md font-semibold">
                Terms &amp; Conditions
              </span>
              <Link
                href="/privacy"
                className="text-paper/70 hover:text-white px-4 py-2 rounded-md transition-colors"
              >
                Privacy Policy
              </Link>
            </div>

            {/* Action buttons */}
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={handlePrint}
                className="inline-flex items-center gap-1.5 px-3 py-2 rounded-md bg-ink2 hover:bg-ink2/80 text-paper/80 hover:text-paper text-xs font-mono transition-colors border border-paper/10"
                title="Print this agreement or save as PDF"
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
                    <span className="w-5 font-mono text-[11px] text-muted/60 group-hover:text-gold shrink-0">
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
                <p className="font-semibold text-ink">Need legal clarification?</p>
                <p className="text-muted text-[11px]">Contact our legal compliance team at any time.</p>
                <a
                  href={`mailto:${legalEmail}`}
                  className="inline-flex items-center gap-1 text-emerald font-semibold text-[11px] hover:underline"
                >
                  {legalEmail} →
                </a>
              </div>
            </div>
          </aside>

          {/* Section Content Column */}
          <main className="lg:col-span-8 order-1 lg:order-2 space-y-8">
            {/* Key Notices Strip */}
            <div className="bg-white border border-paper2 rounded-2xl p-6 shadow-xs">
              <h2 className="font-display font-bold text-lg text-ink mb-3 flex items-center gap-2">
                <span className="w-2.5 h-2.5 rounded-full bg-emerald" />
                Key Summary Highlights
              </h2>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs text-muted">
                <div className="p-3 bg-paper rounded-lg border border-paper2">
                  <span className="font-semibold text-ink block mb-1">Non-Guaranteed Quotes</span>
                  Exchange rates fluctuate with market volatility and liquidity provider execution (ChangeNOW, SimpleSwap).
                </div>
                <div className="p-3 bg-paper rounded-lg border border-paper2">
                  <span className="font-semibold text-ink block mb-1">Blockchain Irreversibility</span>
                  Cryptocurrency transfers to erroneous destination addresses or incompatible chains cannot be reversed.
                </div>
                <div className="p-3 bg-paper rounded-lg border border-paper2">
                  <span className="font-semibold text-ink block mb-1">Compliance &amp; KYC</span>
                  Transactions are subject to identity verification, source of funds inquiries, and sanctions screening.
                </div>
                <div className="p-3 bg-paper rounded-lg border border-paper2">
                  <span className="font-semibold text-ink block mb-1">Third-Party Operations</span>
                  Cryptocurrency routing utilizes independent providers operating under their respective agreements.
                </div>
              </div>
            </div>

            {/* Rendered Sections */}
            {filteredSections.map(section => (
              <article
                key={section.id}
                id={section.id}
                className="bg-white border border-paper2 rounded-2xl p-6 sm:p-8 shadow-xs scroll-mt-24 transition-all hover:border-gold/30"
              >
                {/* Section Header */}
                <div className="flex items-start justify-between gap-4 mb-4 pb-4 border-b border-paper2">
                  <div>
                    <div className="flex items-center gap-2 mb-1">
                      <span className="text-xs font-mono font-semibold px-2 py-0.5 rounded bg-gold/15 text-goldDark border border-gold/30">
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
              <span className="stamp text-gold border-gold/40">OFFICIAL LEGAL RECORD</span>
              <h3 className="font-display text-2xl font-bold text-white">
                PaymentExchange Operating Standards
              </h3>
              <p className="text-paper/70 text-sm max-w-xl mx-auto leading-relaxed">
                By maintaining an active account or using any exchange or wallet interfaces, you confirm acceptance of these Terms &amp; Conditions and our Privacy Policy.
              </p>
              <div className="flex flex-wrap items-center justify-center gap-3 pt-2">
                <Link
                  href="/privacy"
                  className="inline-flex items-center gap-2 bg-gold text-ink font-semibold px-5 py-2.5 rounded-lg hover:opacity-90 text-sm"
                >
                  Read Privacy Policy →
                </Link>
                <Link
                  href="/exchange"
                  className="inline-flex items-center gap-2 border border-paper/20 text-paper font-medium px-5 py-2.5 rounded-lg hover:bg-ink2 text-sm"
                >
                  Return to Exchange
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
