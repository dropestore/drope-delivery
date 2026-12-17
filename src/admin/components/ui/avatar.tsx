import * as React from "react"

import { cn } from "@/lib/utils"
import { initials } from "@/lib/format"

/** Avatar com iniciais e cor estável derivada do nome (ou imagem, quando houver). */
const TONES = [
  "bg-brand-soft text-brand-text",
  "bg-info-soft text-info-text",
  "bg-success-soft text-success-text",
  "bg-violet-soft text-violet-text",
  "bg-warning-soft text-warning-text",
  "bg-danger-soft text-danger-text",
]

function hash(s: string) {
  let h = 0
  for (let i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) | 0
  return Math.abs(h)
}

function Avatar({
  name,
  src,
  size = "default",
  className,
}: {
  name?: string | null
  src?: string | null
  size?: "xs" | "sm" | "default" | "lg"
  className?: string
}) {
  const [failed, setFailed] = React.useState(false)
  const sizes = {
    xs: "size-6 text-[10px] rounded-lg",
    sm: "size-8 text-xs rounded-xl",
    default: "size-10 text-sm rounded-xl",
    lg: "size-14 text-lg rounded-2xl",
  }[size]
  const tone = TONES[hash(name ?? "?") % TONES.length]

  if (src && !failed) {
    return (
      <img
        src={src}
        alt={name ?? ""}
        loading="lazy"
        onError={() => setFailed(true)}
        className={cn("shrink-0 object-cover ring-1 ring-border", sizes, className)}
      />
    )
  }
  return (
    <span
      aria-hidden
      className={cn("inline-flex shrink-0 items-center justify-center font-bold tracking-tight", sizes, tone, className)}
    >
      {initials(name)}
    </span>
  )
}

export { Avatar }
