import { fireEvent, render, screen } from '@testing-library/react'
import { RecipientStep, EMPTY_RECIPIENT, type RecipientValues } from '@/components/private-send/RecipientStep'
import { RECIPIENT } from './fixtures'
import { useState } from 'react'

function Harness(p: { memo?: 'none' | 'optional' | 'required'; asset?: string; network?: string; initial?: Partial<RecipientValues>; onNext?: () => void; onBack?: () => void }) {
  const [v, setV] = useState<RecipientValues>({ ...EMPTY_RECIPIENT, ...p.initial })
  return (
    <RecipientStep
      asset={p.asset ?? 'USDT'}
      network={p.network ?? 'TRX'}
      receiveAmount="100.00000000"
      memo={p.memo ?? 'none'}
      values={v}
      headingRef={{ current: null }}
      onChange={setV}
      onBack={p.onBack ?? (() => {})}
      onNext={p.onNext ?? (() => {})}
    />
  )
}
const submit = () => fireEvent.click(screen.getByRole('button', { name: 'Continue' }))

describe('RecipientStep', () => {
  it('summarises what the recipient gets and has no memo field when the network has none', () => {
    render(<Harness />)
    expect(screen.getByTestId('ps-summary')).toHaveTextContent('100 USDT')
    expect(screen.queryByLabelText(/Memo or tag/)).toBeNull()
  })

  it('blocks Continue on an empty address and focuses the field', () => {
    const onNext = jest.fn()
    render(<Harness onNext={onNext} />)
    submit()
    expect(onNext).not.toHaveBeenCalled()
    expect(screen.getByRole('alert')).toHaveTextContent('Enter the recipient address.')
    expect(screen.getByLabelText(/Recipient USDT address/)).toHaveFocus()
  })

  it('rejects an address for the wrong network', () => {
    const onNext = jest.fn()
    render(<Harness onNext={onNext} initial={{ address: '0x52908400098527886E0F7030069857D2E4169EE7' }} />)
    submit()
    expect(onNext).not.toHaveBeenCalled()
    expect(screen.getByRole('alert')).toHaveTextContent(/Tron address/)
    expect(screen.getByLabelText(/Recipient USDT address/)).toHaveAttribute('aria-invalid', 'true')
  })

  it('requires a memo where the network needs one and focuses it', () => {
    const onNext = jest.fn()
    render(<Harness asset="XRP" network="XRP" memo="required" onNext={onNext} initial={{ address: 'rEb8TK3gBgk5auZkwc6sHnwrGVJH8DuaLh' }} />)
    submit()
    expect(onNext).not.toHaveBeenCalled()
    expect(screen.getByLabelText(/Memo or tag \(required\)/)).toHaveFocus()
    fireEvent.change(screen.getByLabelText(/Memo or tag/), { target: { value: '12345' } })
    submit()
    expect(onNext).toHaveBeenCalled()
  })

  it('treats the memo as optional when the network allows it', () => {
    const onNext = jest.fn()
    render(<Harness asset="XRP" network="XRP" memo="optional" onNext={onNext} initial={{ address: 'rEb8TK3gBgk5auZkwc6sHnwrGVJH8DuaLh' }} />)
    expect(screen.getByLabelText(/Memo or tag \(optional\)/)).toBeInTheDocument()
    submit()
    expect(onNext).toHaveBeenCalled()
  })

  it('goes on with a valid address and goes back', () => {
    const onNext = jest.fn()
    const onBack = jest.fn()
    render(<Harness onNext={onNext} onBack={onBack} initial={{ address: RECIPIENT }} />)
    submit()
    expect(onNext).toHaveBeenCalledTimes(1)
    fireEvent.click(screen.getByRole('button', { name: 'Back' }))
    expect(onBack).toHaveBeenCalled()
  })

  it('checks the optional refund address when one is given', () => {
    const onNext = jest.fn()
    render(<Harness onNext={onNext} initial={{ address: RECIPIENT, refund: 'nope' }} />)
    submit()
    expect(onNext).not.toHaveBeenCalled()
    expect(screen.getByLabelText(/Refund USDT address/)).toHaveFocus()
  })

  it('shows a server error under the address field', () => {
    render(
      <RecipientStep asset="USDT" network="TRX" receiveAmount="5" memo="none" values={{ ...EMPTY_RECIPIENT, address: RECIPIENT }} serverError="The recipient address is not valid for this network." headingRef={{ current: null }} onChange={() => {}} onBack={() => {}} onNext={() => {}} />,
    )
    expect(screen.getByRole('alert')).toHaveTextContent('not valid for this network')
  })
})
