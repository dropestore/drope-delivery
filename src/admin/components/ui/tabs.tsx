import { Tabs as TabsPrimitive } from "@base-ui/react/tabs"

import { cn } from "@/lib/utils"

/**
 * Abas com indicador animado (desliza entre as opções).
 * variant "pill" (padrão): fundo cinza com pílula branca — ideal para filtros.
 * variant "line": sublinhado — ideal para seções de uma página.
 */
function Tabs({ className, ...props }: TabsPrimitive.Root.Props) {
  return <TabsPrimitive.Root data-slot="tabs" className={cn("flex flex-col gap-4", className)} {...props} />
}

function TabsList({
  className,
  variant = "pill",
  children,
  ...props
}: TabsPrimitive.List.Props & { variant?: "pill" | "line" }) {
  return (
    <TabsPrimitive.List
      data-slot="tabs-list"
      data-variant={variant}
      className={cn(
        "group/tabs relative z-0 flex w-fit max-w-full items-center overflow-x-auto scrollbar-hide",
        variant === "pill" && "gap-0.5 rounded-xl bg-muted p-1",
        variant === "line" && "w-full gap-1 border-b border-border",
        className
      )}
      {...props}
    >
      {children}
      <TabsPrimitive.Indicator
        className={cn(
          "absolute -z-10 transition-[left,width,top,height] duration-300 ease-[cubic-bezier(0.16,1,0.3,1)]",
          variant === "pill" &&
            "top-(--active-tab-top) left-(--active-tab-left) h-(--active-tab-height) w-(--active-tab-width) rounded-lg bg-card shadow-card ring-1 ring-border/60",
          variant === "line" &&
            "bottom-0 left-(--active-tab-left) h-0.5 w-(--active-tab-width) rounded-full bg-brand"
        )}
      />
    </TabsPrimitive.List>
  )
}

function TabsTrigger({ className, ...props }: TabsPrimitive.Tab.Props) {
  return (
    <TabsPrimitive.Tab
      data-slot="tabs-trigger"
      className={cn(
        "inline-flex shrink-0 cursor-pointer items-center justify-center gap-1.5 text-sm font-semibold whitespace-nowrap text-muted-foreground transition-colors outline-none hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50 data-active:text-foreground [&_svg]:size-4 [&_svg]:shrink-0",
        "group-data-[variant=pill]/tabs:h-8 group-data-[variant=pill]/tabs:rounded-lg group-data-[variant=pill]/tabs:px-3",
        "group-data-[variant=line]/tabs:h-11 group-data-[variant=line]/tabs:px-3",
        className
      )}
      {...props}
    />
  )
}

function TabsContent({ className, ...props }: TabsPrimitive.Panel.Props) {
  return (
    <TabsPrimitive.Panel
      data-slot="tabs-content"
      className={cn("outline-none data-[hidden]:hidden animate-fade-in", className)}
      {...props}
    />
  )
}

export { Tabs, TabsList, TabsTrigger, TabsContent }
