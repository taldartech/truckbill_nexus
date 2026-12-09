import * as React from "react"

import { cn } from "@/lib/utils"

function blurOnWheel(event: React.WheelEvent<HTMLInputElement>): void {
  event.currentTarget.blur()
}

function Input({
  className,
  type,
  onWheel,
  ...props
}: React.ComponentProps<"input">) {
  const resolvedOnWheel =
    type === "number"
      ? (event: React.WheelEvent<HTMLInputElement>) => {
          blurOnWheel(event)
          onWheel?.(event)
        }
      : onWheel

  return (
    <input
      type={type}
      data-slot="input"
      onWheel={resolvedOnWheel}
      className={cn(
        "border-input file:text-foreground placeholder:text-muted-foreground selection:bg-primary selection:text-primary-foreground flex h-9 w-full min-w-0 rounded-md border bg-transparent px-3 py-1 text-base shadow-xs transition-[color,box-shadow] outline-none file:inline-flex file:h-7 file:border-0 file:bg-transparent file:text-sm file:font-medium disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50 md:text-sm",
        "focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px]",
        "aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40 aria-invalid:border-destructive",
        type === "number" &&
          "[appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none",
        className
      )}
      {...props}
    />
  )
}

export { Input }
