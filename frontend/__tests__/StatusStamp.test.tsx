import { render, screen } from '@testing-library/react'
import StatusStamp from '@/components/shared/StatusStamp'

describe('StatusStamp', () => {
  const cases: [string, string][] = [
    ['Active', 'text-emerald'],
    ['Approved', 'text-emerald'],
    ['Completed', 'text-emerald'],
    ['Closed', 'text-emerald'],
    ['Pending', 'text-gold'],
    ['Open', 'text-gold'],
    ['Suspended', 'text-gold'],
    ['Rejected', 'text-brick'],
    ['Banned', 'text-brick'],
    ['Disabled', 'text-brick'],
    ['Frozen', 'text-brick'],
  ]

  test.each(cases)('renders "%s" with class %s', (status, cls) => {
    render(<StatusStamp status={status} />)
    const el = screen.getByText(status)
    expect(el).toHaveClass('stamp', cls)
  })

  const lowercaseCases: [string, string][] = [
    ['pending', 'text-gold'],
    ['approved', 'text-emerald'],
    ['completed', 'text-emerald'],
    ['rejected', 'text-brick'],
  ]

  test.each(lowercaseCases)('renders backend value "%s" with class %s', (status, cls) => {
    render(<StatusStamp status={status} />)
    expect(screen.getByText(status)).toHaveClass('stamp', cls)
  })

  it('falls back to text-muted for unknown status', () => {
    render(<StatusStamp status="Unknown" />)
    expect(screen.getByText('Unknown')).toHaveClass('stamp', 'text-muted')
  })
})
