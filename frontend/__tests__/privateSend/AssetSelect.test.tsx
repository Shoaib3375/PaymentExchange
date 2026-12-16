import { fireEvent, render, screen } from '@testing-library/react'
import { useState } from 'react'
import { AssetSelect } from '@/components/private-send/AssetSelect'
import { ASSETS } from './fixtures'

function Harness({ onPick }: { onPick?: (i: number) => void }) {
  const [v, setV] = useState(0)
  return (
    <div>
      <AssetSelect assets={ASSETS.data} value={v} onChange={(i) => { setV(i); onPick?.(i) }} />
      <button>outside</button>
    </div>
  )
}

describe('AssetSelect', () => {
  it('opens with the keyboard and moves with the arrows', () => {
    render(<Harness />)
    const button = screen.getByRole('button', { name: 'Asset and network' })
    button.focus()
    fireEvent.keyDown(button, { key: 'ArrowDown' })
    const list = screen.getByRole('listbox')
    expect(button).toHaveAttribute('aria-expanded', 'true')
    expect(list.getAttribute('aria-activedescendant')).toMatch(/opt-0$/)
    fireEvent.keyDown(button, { key: 'ArrowDown' })
    expect(list.getAttribute('aria-activedescendant')).toMatch(/opt-1$/)
    fireEvent.keyDown(button, { key: 'Home' })
    expect(list.getAttribute('aria-activedescendant')).toMatch(/opt-0$/)
    fireEvent.keyDown(button, { key: 'End' })
    expect(list.getAttribute('aria-activedescendant')).toMatch(/opt-1$/)
  })

  it('selects with Enter and returns focus to the button', () => {
    const onPick = jest.fn()
    render(<Harness onPick={onPick} />)
    const button = screen.getByRole('button', { name: 'Asset and network' })
    fireEvent.keyDown(button, { key: 'Enter' })
    fireEvent.keyDown(button, { key: 'ArrowDown' })
    fireEvent.keyDown(button, { key: 'Enter' })
    expect(onPick).toHaveBeenCalledWith(1)
    expect(screen.queryByRole('listbox')).toBeNull()
    expect(button).toHaveFocus()
  })

  it('closes on Escape and on an outside click', () => {
    render(<Harness />)
    const button = screen.getByRole('button', { name: 'Asset and network' })
    fireEvent.click(button)
    expect(screen.getByRole('listbox')).toBeInTheDocument()
    fireEvent.keyDown(button, { key: 'Escape' })
    expect(screen.queryByRole('listbox')).toBeNull()
    expect(button).toHaveFocus()
    fireEvent.click(button)
    fireEvent.mouseDown(screen.getByText('outside'))
    expect(screen.queryByRole('listbox')).toBeNull()
  })

  it('marks the current option as selected and picks by click', () => {
    const onPick = jest.fn()
    render(<Harness onPick={onPick} />)
    fireEvent.click(screen.getByRole('button', { name: 'Asset and network' }))
    expect(screen.getAllByRole('option')[0]).toHaveAttribute('aria-selected', 'true')
    fireEvent.click(screen.getAllByRole('option')[1])
    expect(onPick).toHaveBeenCalledWith(1)
  })

  it('shows the coin image on the button and in the list, and the letter badge when there is none', () => {
    render(<Harness />)
    const button = screen.getByRole('button', { name: 'Asset and network' })
    expect(button.querySelector('img')).toHaveAttribute('src', '/storage/currencies/cn_usdt_trc20.svg')
    fireEvent.click(button)
    const [usdt, xrp] = screen.getAllByRole('option')
    expect(usdt.querySelector('img')).toHaveAttribute('src', '/storage/currencies/cn_usdt_trc20.svg')
    expect(xrp.querySelector('img')).toBeNull()
    expect(xrp).toHaveTextContent(/^X/)
  })

  it('swaps a broken image for the letter badge', () => {
    render(<Harness />)
    const button = screen.getByRole('button', { name: 'Asset and network' })
    const img = button.querySelector('img') as HTMLImageElement
    fireEvent.error(img)
    expect(button.querySelector('img')).toBeNull()
    expect(button).toHaveTextContent(/^U/)
  })
})
