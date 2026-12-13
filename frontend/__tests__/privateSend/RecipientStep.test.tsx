import { fireEvent, render, screen } from '@testing-library/react'
import { RecipientStep } from '@/components/private-send/RecipientStep'

const ADDRESS = 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSa'

function fill(label: RegExp, value: string) {
  fireEvent.change(screen.getByLabelText(label), { target: { value } })
}

describe('RecipientStep', () => {
  it('has no memo field for a network without memos', () => {
    render(<RecipientStep asset="USDT" network="TRX" memo="none" onSubmit={() => {}} />)
    expect(screen.queryByLabelText(/memo or tag/i)).toBeNull()
  })

  it('requires an address and the terms box', () => {
    const onSubmit = jest.fn()
    render(<RecipientStep asset="USDT" network="TRX" memo="none" onSubmit={onSubmit} />)
    fireEvent.click(screen.getByRole('button', { name: 'Create transfer' }))
    expect(onSubmit).not.toHaveBeenCalled()
    expect(screen.getByText('Enter the recipient address.')).toBeInTheDocument()
    expect(screen.getByText(/Confirm the statement above/i)).toBeInTheDocument()
  })

  it('requires a memo when the network needs one', () => {
    const onSubmit = jest.fn()
    render(<RecipientStep asset="XRP" network="XRP" memo="required" onSubmit={onSubmit} />)
    fill(/Recipient XRP address/i, 'rEb8TK3gBgk5auZkwc6sHnwrGVJH8DuaLh')
    fireEvent.click(screen.getByLabelText(/cannot be reversed/i))
    fireEvent.click(screen.getByRole('button', { name: 'Create transfer' }))
    expect(onSubmit).not.toHaveBeenCalled()
    expect(screen.getByText('This network needs a memo or tag.')).toBeInTheDocument()

    fill(/^Memo or tag \(required\)/i, '12345')
    fireEvent.click(screen.getByRole('button', { name: 'Create transfer' }))
    expect(onSubmit).toHaveBeenCalledWith({
      recipient_address: 'rEb8TK3gBgk5auZkwc6sHnwrGVJH8DuaLh',
      recipient_extra_id: '12345',
      refund_address: null,
      refund_extra_id: null,
      acknowledge_terms: true,
    })
  })

  it('treats the memo as optional where the network allows it', () => {
    const onSubmit = jest.fn()
    render(<RecipientStep asset="TON" network="TON" memo="optional" onSubmit={onSubmit} />)
    fill(/Recipient TON address/i, 'EQ'.padEnd(48, 'a'))
    fireEvent.click(screen.getByLabelText(/cannot be reversed/i))
    fireEvent.click(screen.getByRole('button', { name: 'Create transfer' }))
    expect(onSubmit).toHaveBeenCalledWith(expect.objectContaining({ recipient_extra_id: null, acknowledge_terms: true }))
  })

  it('submits trimmed values and an optional refund address', () => {
    const onSubmit = jest.fn()
    render(<RecipientStep asset="USDT" network="TRX" memo="none" onSubmit={onSubmit} />)
    fill(/Recipient USDT address/i, `  ${ADDRESS}  `)
    fill(/^Refund USDT address/i, ' TJRabPrwbZy45sbavfcjinPJC18kjpRTvb ')
    fireEvent.click(screen.getByLabelText(/cannot be reversed/i))
    fireEvent.click(screen.getByRole('button', { name: 'Create transfer' }))
    expect(onSubmit).toHaveBeenCalledWith({
      recipient_address: ADDRESS,
      recipient_extra_id: null,
      refund_address: 'TJRabPrwbZy45sbavfcjinPJC18kjpRTvb',
      refund_extra_id: null,
      acknowledge_terms: true,
    })
  })

  it('disables the button while submitting and shows a server error without the address', () => {
    render(<RecipientStep asset="USDT" network="TRX" memo="none" submitting error="The recipient address is not valid for this network." onSubmit={() => {}} />)
    expect(screen.getByRole('button', { name: 'Creating…' })).toBeDisabled()
    expect(screen.getByTestId('ps-recipient-error')).toHaveTextContent('not valid for this network')
  })
})
