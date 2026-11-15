import { useState } from 'react'
import { render, screen, fireEvent } from '@testing-library/react'
import { ProviderRow, GuestConfirmFields, guestFieldErrors, fmtAmount, NetBadge } from '@/components/shared/QuoteWizardParts'

// jsdom has no layout engine, so "narrow" is asserted through the style
// contract that prevents overflow: a 320px parent, min-width:0 on the flex
// children, ellipsis on text, tooltips carrying the full value.
function Narrow({ children }: { children: React.ReactNode }) {
  return <div style={{ width: 320 }} data-testid="narrow">{children}</div>
}

const base = {
  label: 'A Very Long Provider Name That Cannot Fit',
  color: '#10B981', logoUrl: null, isSelected: false, isBest: false,
  rateType: 'floating', etaMinutes: 12,
  receiveAmount: '35.904941123456', rate: '35.9049', sellTicker: 'BTC', buyTicker: 'ETH', diffPct: -0.5,
  onSelect: () => {},
}

describe('ProviderRow at narrow width', () => {
  it('truncates the name and keeps the full name in a tooltip', () => {
    render(<Narrow><ProviderRow {...base} /></Narrow>)
    const name = screen.getByText(base.label)
    expect(name).toHaveAttribute('title', base.label)
    expect(name.style.textOverflow).toBe('ellipsis')
    expect(name.style.whiteSpace).toBe('nowrap')
    expect(name.style.minWidth).toMatch(/^0(px)?$/)
  })

  it('limits amount precision and exposes the full value as a tooltip', () => {
    render(<Narrow><ProviderRow {...base} /></Narrow>)
    const amount = screen.getByText(/35\.904941 ETH/)
    expect(amount.textContent).toBe('35.904941 ETH')
    expect(amount).toHaveAttribute('title', '35.904941123456 ETH')
    expect(amount.style.fontVariantNumeric).toBe('tabular-nums')
    expect(amount.style.textOverflow).toBe('ellipsis')
    // right-aligned column that can shrink instead of wrapping onto the name
    const col = amount.parentElement as HTMLElement
    expect(col.style.textAlign).toBe('right')
    expect(col.style.minWidth).toMatch(/^0(px)?$/)
  })

  it('shows tickers without the network suffix', () => {
    render(<Narrow><ProviderRow {...base} buyTicker="ETH" /></Narrow>)
    expect(screen.queryByText(/ERC20/)).toBeNull()
  })

  it('disables the row and shows the cap message when over the guest limit', () => {
    const onSelect = jest.fn()
    render(<Narrow><ProviderRow {...base} capMessage="Amounts above $2,000 need verification" onSelect={onSelect} /></Narrow>)
    const row = screen.getByRole('radio')
    expect(row).toBeDisabled()
    expect(screen.getByText('Amounts above $2,000 need verification')).toBeInTheDocument()
    fireEvent.click(row)
    expect(onSelect).not.toHaveBeenCalled()
  })

  it('selects on click when allowed', () => {
    const onSelect = jest.fn()
    render(<Narrow><ProviderRow {...base} onSelect={onSelect} /></Narrow>)
    fireEvent.click(screen.getByRole('radio'))
    expect(onSelect).toHaveBeenCalledTimes(1)
  })
})

describe('fmtAmount / NetBadge', () => {
  it('limits precision', () => {
    expect(fmtAmount('35.904941123456')).toBe('35.904941')
    expect(fmtAmount('0.000012345678')).toBe('0.00001235')
    expect(fmtAmount('nope')).toBe('—')
  })
  it('renders a network badge only when given a label', () => {
    const { container, rerender } = render(<NetBadge label={null} />)
    expect(container.textContent).toBe('')
    rerender(<NetBadge label="Ethereum" />)
    expect(screen.getByText('Ethereum')).toBeInTheDocument()
  })
})

function Harness({ buyAsset = 'ETH-ERC20' }: { buyAsset?: string }) {
  const [v, setV] = useState({ destination: '', memo: '', refund: '', email: '' })
  const errors = guestFieldErrors(v, buyAsset, 'BTC', 'Ethereum', null)
  return (
    <Narrow>
      <GuestConfirmFields values={v} onChange={p => setV(s => ({ ...s, ...p }))} buyTicker="ETH" buyNetworkLabel="Ethereum" sellTicker="BTC" errors={errors} />
    </Narrow>
  )
}

describe('GuestConfirmFields at narrow width', () => {
  it('states that no account or KYC is needed and lists the optional fields', () => {
    render(<Harness />)
    expect(screen.getByText(/No account or KYC needed/)).toBeInTheDocument()
    expect(screen.getByLabelText(/Your ETH address \(Ethereum\)/)).toBeInTheDocument()
    expect(screen.getByLabelText(/Refund address \(BTC\)/)).toBeInTheDocument()
    expect(screen.getByLabelText(/Email/)).toBeInTheDocument()
    expect(screen.getByLabelText(/Memo/)).toBeInTheDocument()
  })

  it('shows a network-aware message for a bad recipient address after blur', () => {
    render(<Harness />)
    const input = screen.getByLabelText(/Your ETH address/)
    fireEvent.change(input, { target: { value: 'bc1qnotanethaddress' } })
    expect(screen.queryByRole('alert')).toBeNull()
    fireEvent.blur(input)
    expect(screen.getByRole('alert').textContent).toMatch(/EVM address.*Ethereum/)
    expect(input).toHaveAttribute('aria-invalid', 'true')
    expect(input.style.minWidth).toMatch(/^0(px)?$/)
    expect(input.style.width).toBe('100%')
  })

  it('accepts a valid EVM address and rejects a malformed email', () => {
    render(<Harness />)
    const addr = screen.getByLabelText(/Your ETH address/)
    fireEvent.change(addr, { target: { value: '0x' + 'a'.repeat(40) } })
    fireEvent.blur(addr)
    expect(screen.queryByRole('alert')).toBeNull()
    const email = screen.getByLabelText(/Email/)
    fireEvent.change(email, { target: { value: 'nope' } })
    fireEvent.blur(email)
    expect(screen.getByRole('alert').textContent).toMatch(/valid email/)
  })
})

describe('guestFieldErrors', () => {
  it('requires the destination and validates by network', () => {
    expect(guestFieldErrors({ destination: '', memo: '', refund: '', email: '' }, 'BTC', 'ETH-ERC20').destination).toBeTruthy()
    expect(guestFieldErrors({ destination: '0x' + 'b'.repeat(40), memo: '', refund: '', email: '' }, 'USDT-ERC20', 'BTC')).toEqual({})
    expect(guestFieldErrors({ destination: '0x' + 'b'.repeat(40), memo: '', refund: '', email: '' }, 'BTC', 'ETH-ERC20').destination).toMatch(/Bitcoin/)
  })
})
