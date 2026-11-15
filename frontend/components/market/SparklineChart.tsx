'use client'

interface SparklineChartProps {
  data: number[]
  width?: number
  height?: number
  isPositive?: boolean
}

export default function SparklineChart({
  data = [],
  width = 120,
  height = 36,
  isPositive = true,
}: SparklineChartProps) {
  if (!data || data.length < 2) {
    return <div style={{ width, height }} className="bg-paper2/50 rounded" />
  }

  const min = Math.min(...data)
  const max = Math.max(...data)
  const range = max - min === 0 ? 1 : max - min

  // Calculate coordinates with 3px vertical padding
  const paddingY = 4
  const usableHeight = height - paddingY * 2
  const stepX = (width - 4) / (data.length - 1)

  const points = data.map((val, idx) => {
    const x = idx * stepX + 2
    const y = height - paddingY - ((val - min) / range) * usableHeight
    return { x, y }
  })

  // Build SVG smooth path command
  let pathD = `M ${points[0].x} ${points[0].y}`
  for (let i = 0; i < points.length - 1; i++) {
    const curr = points[i]
    const next = points[i + 1]
    const cpX = (curr.x + next.x) / 2
    pathD += ` C ${cpX} ${curr.y}, ${cpX} ${next.y}, ${next.x} ${next.y}`
  }

  const strokeColor = isPositive ? '#10B981' : '#F43F5E'
  const gradId = `spark-grad-${Math.random().toString(36).slice(2, 7)}`

  // Build closed area path for subtle gradient fill
  const areaD = `${pathD} L ${points[points.length - 1].x} ${height} L ${points[0].x} ${height} Z`

  return (
    <svg
      width={width}
      height={height}
      viewBox={`0 0 ${width} ${height}`}
      className="overflow-visible"
    >
      <defs>
        <linearGradient id={gradId} x1="0" y1="0" x2="0" y2="1">
          <stop offset="0%" stopColor={strokeColor} stopOpacity="0.25" />
          <stop offset="100%" stopColor={strokeColor} stopOpacity="0.0" />
        </linearGradient>
      </defs>
      <path d={areaD} fill={`url(#${gradId})`} />
      <path
        d={pathD}
        fill="none"
        stroke={strokeColor}
        strokeWidth="2"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </svg>
  )
}
