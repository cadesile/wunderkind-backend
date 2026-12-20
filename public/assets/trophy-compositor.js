// Admin + landing trophy compositor — GENERATED, DO NOT EDIT BY HAND.
//
// Regenerate:  bash scripts/build-trophy-compositor.sh
//
// Source:      assets/Components/trophy16/trophy16.ts
// Source sha:  2289f7cc9f3e8503
//
// No build timestamp on purpose: the output is then byte-identical when
// the source has not changed, so a rebuild produces an empty diff and
// any diff at all means the sprite really moved.
//
// Everything below is that file passed through esbuild (type-stripping
// only, no other transformation) plus scripts/trophy-compositor/entry.ts,
// which adapts it to the window API the trophy widget, the admin leagues
// screen and the landing page's honours board call. The build verifies
// the source against its pixel-hash parity fixture first, so a drifted
// port fails rather than shipping.
//
// Exposes: window.composeTrophySvg(config, scale, opts)
//          window.randomTrophyConfig()
//          window.TROPHY_SPRITE_OPTIONS, window.DEFAULT_TROPHY_CONFIG
//          window.TROPHY_BG, window.TROPHY_SPRITE_SIZE
(() => {
  var __defProp = Object.defineProperty;
  var __getOwnPropSymbols = Object.getOwnPropertySymbols;
  var __hasOwnProp = Object.prototype.hasOwnProperty;
  var __propIsEnum = Object.prototype.propertyIsEnumerable;
  var __defNormalProp = (obj, key, value) => key in obj ? __defProp(obj, key, { enumerable: true, configurable: true, writable: true, value }) : obj[key] = value;
  var __spreadValues = (a, b) => {
    for (var prop in b || (b = {}))
      if (__hasOwnProp.call(b, prop))
        __defNormalProp(a, prop, b[prop]);
    if (__getOwnPropSymbols)
      for (var prop of __getOwnPropSymbols(b)) {
        if (__propIsEnum.call(b, prop))
          __defNormalProp(a, prop, b[prop]);
      }
    return a;
  };

  // trophy16.ts (from the shared assets, see header)
  var W = 32;
  var H = 42;
  var CX = 16;
  var BASE = 39;
  var TROPHY_CONTENT_ROWS = BASE + 1;
  var TROPHY_WIDTH = W + 2;
  var TROPHY_HEIGHT = H + 2;
  var OUTLINE = "#1d1612";
  var TROPHY_BG = "#2a8a86";
  var METALS = {
    gold: ["#fff6b8", "#ffdc4f", "#f6b62e", "#e08f1e", "#b8641a", "#7a3d12"],
    silver: ["#ffffff", "#e6eaee", "#c5ccd3", "#9aa3ad", "#6f7782", "#4a5058"],
    bronze: ["#ffe0c0", "#f0b07a", "#d08850", "#a86430", "#7a4420", "#4e2a12"]
  };
  var WOOD = ["#9a5f3a", "#7a4329", "#5e321f", "#472516", "#331a10"];
  var GOLD_PARTS = /* @__PURE__ */ new Set(["rim", "band", "frim", "knot", "handle", "finial", "emblem", "plaque", "ball"]);
  var WOODP = /* @__PURE__ */ new Set(["ptop", "plinth", "pbase"]);
  var KIT_COLORS = ["#c8202f", "#7a1f2b", "#f07a1a", "#f2c230", "#1f8a4c", "#0f4d33", "#7fb8e6", "#1f4fb8", "#1b2a4a", "#5b2c83", "#f4f3ee", "#1a1a1a"];
  var TROPHY_STYLES = [
    { id: "classic", label: "Classic" },
    { id: "goblet", label: "Goblet" },
    { id: "loving", label: "Loving cup" },
    { id: "urn", label: "Urn" },
    { id: "chalice", label: "Chalice" },
    { id: "tall", label: "Tall cup" },
    { id: "winged", label: "Winged" },
    { id: "league", label: "League cup" },
    { id: "ball", label: "Ball" },
    { id: "bowl", label: "Bowl" },
    // Award shapes (append only: the legacy fold spreads trophy-1..8 over the first entries).
    { id: "golden_boot", label: "Award: Boot" },
    { id: "playmaker", label: "Award: Football" },
    { id: "iron_man", label: "Award: Shield" },
    { id: "prestige_crown", label: "Award: Crown" },
    { id: "hall_of_fame", label: "Award: Star" },
    { id: "the_architect", label: "Award: Column" },
    { id: "twelfth_man", label: "Award: Scarf and 12" },
    { id: "club_goals", label: "Award: Goal" },
    { id: "club_assists", label: "Award: Medal" },
    { id: "record_breaker", label: "Award: Lightning bolt" },
    { id: "big_spender", label: "Award: Money bag" },
    { id: "career_earnings", label: "Award: Coin stacks" },
    { id: "cup_star", label: "Star cup" },
    { id: "cup_laurel", label: "Laurel cup" },
    { id: "cup_grand", label: "Grand lidded cup" },
    { id: "cup_salver", label: "Salver" },
    { id: "cup_ribbon", label: "Ribboned cup" },
    { id: "cup_globe", label: "Globe" }
  ];
  var TROPHY_FINISHES = [
    { id: "gold", label: "Gold" },
    { id: "twotone", label: "Gold & silver" },
    { id: "silver", label: "Silver" },
    { id: "bronze", label: "Bronze" }
  ];
  var DEFAULT_TROPHY_CONFIG = {
    style: "classic",
    finish: "gold",
    ribbons: true,
    ribbonPrimary: "#c8202f",
    ribbonSecondary: "#f4f3ee"
  };
  var AWARD_MAP_ROWS = 33;
  var AWARD_FLAT = {
    D: "#2b3036",
    W: "#f4f3ee",
    R: "#c8202f",
    B: "#1f4fb8",
    G: "#2f9a4a",
    g: "#1f7a3a",
    P: "#5b2c83",
    C: "#7fb8e6",
    S: "#c5ccd3"
  };
  var AWARD_MAPS = {
    golden_boot: [
      "................................",
      "................................",
      ".......NNNNNNNNNN...............",
      ".......NNNNNNNNNN...............",
      "........MMMMMMMM................",
      "........MMMMMMMM................",
      "........MMWWWWWM................",
      "........MMMMMMMM................",
      "........MMMMMMMM................",
      "........MMWWWWWM................",
      "........MMMMMMMM................",
      "........MMMMMMMM................",
      "........MMWWWWWM................",
      "........MMMMMMMM................",
      "........MMMMMMMM................",
      "........MMMMMMMMM...............",
      "........MMMMMMMMMMM.............",
      ".......MMMMMMMMMMMMMM...........",
      ".......MMMMMMMMMMMMMMMM.........",
      ".......MMMMMMMMMMMMEEMMMM.......",
      ".......MMMMMMMMMMEEMMMMMMM......",
      "......MMMMMMMMMEEMMMMMMMMMM.....",
      "......MMMMMMMEEMMMMMMMMMMMMM....",
      "......MMMMMEEMMMMMMMMMMMMMMM....",
      "......MMMMMMMMMMMMMMMMMMMMMMM...",
      "......MMMMMMMMMMMMMMMMMMMMMMM...",
      ".....DDDDDDDDDDDDDDDDDDDDDDDD...",
      "......DDDDDDDDDDDDDDDDDDDDDD....",
      "........DD..DD.....DD...DD......",
      "..............OOOO..............",
      "..............OOOO..............",
      "............OOOOOOOO............",
      "...........OOOOOOOOOO..........."
    ],
    playmaker: [
      "................................",
      ".............MEEEEM.............",
      "...........MMMEEEEMMM...........",
      ".........MMMMMMMMMMMMMM.........",
      "........MMMMMMMEEMMMMMMM........",
      "........MMMMMMMEEMMMMMMM........",
      ".......MMMMMMMMEEMMMMMMMM.......",
      ".......MMMMMMMEEEEMMMMMMM.......",
      "......EMMMMMMEEEEEEMMMMMME......",
      "......EEMMEEEEEEEEEEEEMMEE......",
      "......EEMMMMMEEEEEEMMMMMEE......",
      "......EMMMMMMMEEEEMMMMMMME......",
      "......MMMMMMEMMMMMMEMMMMMM......",
      "......MMMMMEMMMMMMMMEMMMMM......",
      ".......MMMMEMMMMMMMMEMMMM.......",
      ".......MMMEMMMMMMMMMMEMMM.......",
      "........MEEMMMMMMMMMMEEM........",
      "........MEEEMMMMMMMMEEEM........",
      ".........MEMMMMMMMMMMEM.........",
      "...........MMMMMMMMMM...........",
      ".............MMMMMM.............",
      "................................",
      ".............NNNNNN.............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      ".............OOOOOO.............",
      "............OOOOOOOO............",
      "...........OOOOOOOOOO..........."
    ],
    iron_man: [
      "................................",
      "................................",
      ".....NNNNNNNNNNNNNNNNNNNNNN.....",
      ".....MMMMMMMMMRRRRMMMMMMMMM.....",
      ".....MMMMMMMMMRRRRMMMMMMMMM.....",
      ".....MMMMMMMMMRRRRMMMMMMMMM.....",
      ".....MMMMMMMMMRRRRMMMMMMMMM.....",
      ".....MMMMMMMMMRRRRMMMMMMMMM.....",
      ".....MMMMMMMMMRRRRMMMMMMMMM.....",
      ".....RRRRRRRRRRRRRRRRRRRRRR.....",
      ".....RRRRRRRRRRRRRRRRRRRRRR.....",
      ".....RRRRRRRRRRRRRRRRRRRRRR.....",
      ".....MMMMMMMMMRRRRMMMMMMMMM.....",
      ".....MMMMMMMMMRRRRMMMMMMMMM.....",
      ".....MMMMMMMMMRRRRMMMMMMMMM.....",
      ".....MMMMMMMMMRRRRMMMMMMMMM.....",
      "......MMMMMMMMRRRRMMMMMMMM......",
      ".......MMMMMMMRRRRMMMMMMM.......",
      ".......MMMMMMMRRRRMMMMMMM.......",
      "........MMMMMMRRRRMMMMMM........",
      ".........MMMMMRRRRMMMMM.........",
      "..........MMMMRRRRMMMM..........",
      "...........MMMRRRRMMM...........",
      "...........MMMRRRRMMM...........",
      "............MMRRRRMM............",
      ".............MRRRRM.............",
      "..............RRRR..............",
      "..............RRRR..............",
      "..............RRRR..............",
      "...............MM...............",
      ".............OOOOOO.............",
      "............OOOOOOOO............",
      "...........OOOOOOOOOO..........."
    ],
    prestige_crown: [
      "................................",
      "...............LL...............",
      "...............LL...............",
      "...............MM...............",
      ".....LL........MM........LL.....",
      ".....LL.......MMMM.......LL.....",
      ".....M.......MMMMMM.......M.....",
      ".....MM.....MMMMMMMM.....MM.....",
      ".....MM.....MMMMMMMM.....MM.....",
      ".....MMM...MMMMMMMMMM...MMM.....",
      ".....MMMM.MMMMMMMMMMMM.MMMM.....",
      ".....MMMMMMMMMMMMMMMMMMMMMM.....",
      ".....MMMMMMMMMMRRMMMMMMMMMM.....",
      ".....MMMMMMMMMMRRMMMMMMMMMM.....",
      ".....MMMMCCMMMMRRMMMMCCMMMM.....",
      ".....MMMMCCMMMMMMMMMMCCMMMM.....",
      ".....MMMMMMMMMMMMMMMMMMMMMM.....",
      ".....MMMMMMMMMMMMMMMMMMMMMM.....",
      ".....NNNNNNNNNNNNNNNNNNNNNN.....",
      ".....NNNRRNNRRNBBNRRNNRRNNN.....",
      ".....NNNRRNNRRNBBNRRNNRRNNN.....",
      ".....NNNNNNNNNNNNNNNNNNNNNN.....",
      "..........PPPPPPPPPPPP..........",
      "......PPPPPPPPPPPPPPPPPPPP......",
      "...PPPPPPPPPPPPPPPPPPPPPPPPPP...",
      "..PPPPPPPPPPPPPPPPPPPPPPPPPPPP..",
      "..PPPPPPPPPPPPPPPPPPPPPPPPPPPP..",
      "..LLPPPPPPPPPPPPPPPPPPPPPPPPLL..",
      "..LLPPPPPPPPPPPPPPPPPPPPPPPPLL..",
      "..LLPPPPPPPPPPPPPPPPPPPPPPPPLL..",
      "......PPPPPPPPPPPPPPPPPPPP......",
      "..........PPPPPPPPPPPP..........",
      "................................"
    ],
    hall_of_fame: [
      "................................",
      "................................",
      "...............MM...............",
      "...............MM...............",
      "...............MM...............",
      "..............MMMM..............",
      "..............MMMM..............",
      ".............MMMMMM.............",
      ".....MMMMMMMMMMMMMMMMMMMMMM.....",
      "......MMMMMMMMMMMMMMMMMMMM......",
      "........MMMMMMCCCCMMMMMM........",
      ".........MMMMMCCCCMMMMM.........",
      "..........MMMMCCCCMMMM..........",
      "...........MMMMMMMMMM...........",
      "...........MMMMMMMMMM...........",
      "...........MMMMMMMMMM...........",
      "...........MMMMMMMMMM...........",
      "..........MMMMM..MMMMM..........",
      "..........MMM......MMM..........",
      "..........MM........MM..........",
      ".........M............M.........",
      "..............NNNN..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      ".............OOOOOO.............",
      "............OOOOOOOO............",
      "...........OOOOOOOOOO..........."
    ],
    the_architect: [
      "................................",
      "...............MM...............",
      ".............MMMMMM.............",
      "...........MMMMMMMMMM...........",
      "........MMMMMMMMMMMMMMMM........",
      "......MMMMMMMMMMMMMMMMMMMM......",
      "....MMMMMMMMMMMMMMMMMMMMMMMM....",
      "....NNNNNNNNNNNNNNNNNNNNNNNN....",
      "....NNNNNNNNNNNNNNNNNNNNNNNN....",
      ".....NNNNNNNNNNNNNNNNNNNNNN.....",
      "......NNNNNNNNNNNNNNNNNNNN......",
      ".......MMMM...MMMM...MMMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMEM...MEEM...MEMM.......",
      ".......MMMM...MMMM...MMMM.......",
      ".....NNNNNNNNNNNNNNNNNNNNNN.....",
      ".....NNNNNNNNNNNNNNNNNNNNNN.....",
      "....OOOOOOOOOOOOOOOOOOOOOOOO....",
      "....OOOOOOOOOOOOOOOOOOOOOOOO....",
      "...OOOOOOOOOOOOOOOOOOOOOOOOOO...",
      "...OOOOOOOOOOOOOOOOOOOOOOOOOO..."
    ],
    twelfth_man: [
      "................................",
      "................................",
      "................................",
      ".RRWWWRRRWWWRRRWWWRRRWWWRRRWWWR.",
      ".RRWWWRRRWWWRRRWWWRRRWWWRRRWWWR.",
      ".RRWWWRRRWWWRRRWWWRRRWWWRRRWWWR.",
      ".RRWWWRRRWWWRRRWWWRRRWWWRRRWWWR.",
      ".RRWWWRRRWWWRRRWWWRRRWWWRRRWWWR.",
      ".RRWWWRRRWWWRRRWWWRRRWWWRRRWWWR.",
      ".RRWWWRRRWWWRRRWWWRRRWWWRRRWWWR.",
      ".W.W.W....................W.W.W.",
      ".W.W.W....................W.W.W.",
      ".W.W.W....................W.W.W.",
      "................................",
      "..........MMM.....NNNNNN........",
      ".........MMMM....NNNNNNNN.......",
      "........MMMMM...NNNN..NNNN......",
      "..........MMM...NNN....NNN......",
      "..........MMM..........NNN......",
      "..........MMM.........NNNN......",
      "..........MMM........NNNN.......",
      "..........MMM.......NNNN........",
      "..........MMM......NNNN.........",
      "..........MMM.....NNNN..........",
      "..........MMM....NNNN...........",
      "..........MMM...NNNN............",
      ".......MMMMMMM..NNNNNNNNNN......",
      ".......MMMMMMM..NNNNNNNNNN......",
      "..............OOOO..............",
      "..............OOOO..............",
      "............OOOOOOOO............",
      "...........OOOOOOOOOO...........",
      "..........OOOOOOOOOOOO.........."
    ],
    club_goals: [
      "................................",
      "................................",
      "................................",
      "................................",
      "................................",
      "................................",
      "..MMMMMMMMMMMMMMMMMMMMMMMMMMMM..",
      "..MMMMMMMMMMMMMMMMMMMMMMMMMMMM..",
      "..MMMMMMMMMMMMMMMMMMMMMMMMMMMM..",
      "..MMM.S..S..S..S..S..S..S..MMM..",
      "..MMMSSSSSSSSSSSSSSSSSSSSSSMMM..",
      "..MMM.S..S..S..S..S..S..S..MMM..",
      "..MMM.S..S..S..S..S..S..S..MMM..",
      "..MMMSSSSSSSSSSSSSSSSSSSSSSMMM..",
      "..MMM.S..S..S..S..S..S..S..MMM..",
      "..MMM.S..S..S..S..S..S..S..MMM..",
      "..MMMSSSSSSSSSSSSSSSSSSSSSSMMM..",
      "..MMM.S..S..S..S..S..S..S..MMM..",
      "..MMM.S..S..S..S..S..S..S..MMM..",
      "..MMMSSSSSSSSSSWWSSSSSSSSSSMMM..",
      "..MMM.S..S..SWWWWWW..S..S..MMM..",
      "..MMM.S..S..WDWWWWDW.S..S..MMM..",
      "..MMMSSSSSSSWWWDDWWWSSSSSSSMMM..",
      "..MMM.S..S..WWWDDWWW.S..S..MMM..",
      "..MMM.S..S..WWWDDWWW.S..S..MMM..",
      "..MMMSSSSSSSWWWWWWWWSSSSSSSMMM..",
      "..MMM.S..S..SDWWWWD..S..S..MMM..",
      "..MMM.S..S..S..WW.S..S..S..MMM..",
      "..NNNNNNNNNNNNNNNNNNNNNNNNNNNN..",
      "..NNNNNNNNNNNNNNNNNNNNNNNNNNNN..",
      "............OOOOOOOO............",
      "...........OOOOOOOOOO...........",
      "..........OOOOOOOOOOOO.........."
    ],
    club_assists: [
      "....RRRRRR............BBBBBB....",
      ".....RRRRRR..........BBBBBB.....",
      "......RRRRR..........BBBBB......",
      ".......RRRRR........BBBBB.......",
      ".......RRRRRR......BBBBBB.......",
      "........RRRRR......BBBBB........",
      ".........RRRRR....BBBBB.........",
      "..........RRRR....BBBB..........",
      "...........RRRR..BBBB...........",
      "...........RRRRRBBBBB...........",
      "............RRRRBBBB............",
      ".............RNNNNB.............",
      ".............MMMMMM.............",
      "...........MMMMMMMMMM...........",
      "..........MMMMNNNNMMMM..........",
      ".........MMMNNNNNNNNMMM.........",
      ".........MMNNNNNNNNNNMM.........",
      "........MMMNNNNEENNNNMMM........",
      "........MMNNNNNEENNNNNMM........",
      "........MMNNEEEEEEEENNMM........",
      "........MMNNNEEEEEENNNMM........",
      "........MMNNNNEEEENNNNMM........",
      "........MMMNNNEEEENNNMMM........",
      ".........MMNNENNNNENNMM.........",
      ".........MMMNNNNNNNNMMM.........",
      "..........MMMMNNNNMMMM..........",
      "...........MMMMMMMMMM...........",
      ".............MMMMMM.............",
      "...............OO...............",
      "..............OOOO..............",
      ".............OOOOOO.............",
      "............OOOOOOOO............",
      "...........OOOOOOOOOO..........."
    ],
    record_breaker: [
      "................................",
      "....................MMM.........",
      "...................MMM..........",
      "..................MMMM..........",
      "..................MMM...........",
      ".................MMMM...........",
      "................MMMM............",
      "...............MMMMM............",
      "...............MMMMM............",
      "..............MMMMM.............",
      ".............MMMMMM.............",
      ".............MMMMM..............",
      "............MMMMMMMMMMMMM.......",
      "...........MMMMMMMMMMMMM........",
      "..........MMMMMMMMMMMMM.........",
      "..........MMMMMMMMMMMM..........",
      ".........MMMMMMMMMMMMM..........",
      "........MMMMMMMMMMMMM...........",
      "...............MMMMM............",
      "...............MMMM.............",
      "..............MMMMM.............",
      "..............MMMM..............",
      "..............MMM...............",
      ".............MMMM...............",
      ".............MMM................",
      ".............MM.................",
      "............MM..................",
      "............MM..................",
      "............M...................",
      "...........M....................",
      "................................",
      ".........OOOOOOOOOOOOOO.........",
      ".........OOOOOOOOOOOOOO........."
    ],
    big_spender: [
      "................................",
      "................................",
      "...............M................",
      ".........M....MMM.....M.........",
      ".........MMM.MMMMM..MM..........",
      "..........MMMMMMMMMMMM..........",
      "..........MMMMMMMMMMMM..........",
      "..........MMMMMMMMMMM...........",
      "...........MMMMMMMMMM...........",
      "............MMMMMMMM............",
      "............MMMMMMMM............",
      "..........RRRRRRRRRRRR..........",
      "..........RRRRRRRRRRRR..........",
      "...........MMMMMMMMMM...........",
      ".........MMMMMMMMMMMMMM.........",
      "........MMMMMMMMMMMMMMMM........",
      ".......MMMMMMMMMMMMMMMMMM.......",
      "......MMMMMMMMEEEEMMMMMMMM......",
      "......MMMMMMMEEMMEEMMMMMMM......",
      "......MMMMMMMEEMMMMMMMMMMM......",
      ".....MMMMMMMMEEMMMMMMMMMMMM.....",
      ".....MMMMMMMMEEEEEMMMMMMMMM.....",
      ".....MMMMMMMMEEMMMMMMMMMMMM.....",
      ".....MMMMMMMMEEMMMMMMMMMMMM.....",
      ".....MMMMMMMMEEEEEEMMMMMMMM.....",
      "......MMMMMMMMMMMMMMMMMMMM......",
      "......MMMMMMMMMMMMMMMMMMMM......",
      "......MMMMMMMMMMMMMMMMMMMM......",
      ".......MMMMMMMMMMMMMMMMMM.......",
      "........MMMMMMMMMMMMMMMM........",
      ".........MMMMMMMMMMMMMM.........",
      "...........MMMMMMMMMM...........",
      "................................"
    ],
    career_earnings: [
      "................................",
      "................................",
      "................................",
      "................................",
      "................................",
      "................................",
      ".............LLLLLL.............",
      ".............NNNNNN.............",
      ".............NNNNNN.............",
      ".............EEEEEE.............",
      ".............NNNNNN.............",
      ".............NNNNNN.............",
      ".............EEEEEE.............",
      ".............NNNNNN.............",
      "....LLLLLLL..NNNNNN..LLLLLLL....",
      "....EEEEEEE..EEEEEE..EEEEEEE....",
      "....MMMMMMM..NNNNNN..MMMMMMM....",
      "....MMMMMMM..NNNNNN..MMMMMMM....",
      "....EEEEEEE..EEEEEE..EEEEEEE....",
      "....MMMMMMM..NNNNNN..MMMMMMM....",
      "....MMMMMMM..NNNNNN..MMMMMMM....",
      "....EEEEEEE..EEEEEE..EEEEEEE....",
      "....MMMMMMM..NNNNNN..MMMMMMM....",
      "....MMMMMMM..NNNNNN..MMMMMMM....",
      "....EEEEEEE..EEEEEE..EEEEEEE....",
      "....MMMMMMM..NNNNNN..MMMMMMM....",
      "....MMMMMMM..NNNNNN..MMMMMMM....",
      "....EEEEEEE..EEEEEE..EEEEEEE....",
      "....MMMMMMM..NNNNNN..MMMMMMM....",
      "....MMMMMMM..NNNNNN..MMMMMMM....",
      "....EEEEEEE..EEEEEE..EEEEEEE....",
      "....MMMMMMM..NNNNNN..MMMMMMM....",
      "....MMMMMMM..NNNNNN..MMMMMMM...."
    ],
    cup_star: [
      "................................",
      "................................",
      ".....NNNNNNNNNNNNNNNNNNNNNN.....",
      "......MMMMMMMMMMMMMMMMMMMM......",
      "...NNNMMMMMMMMMMMMMMMMMMMMNNN...",
      "..NNNNMMMMMMMMMMMMMMMMMMMMNNNN..",
      "..NN..MMMMMMMMMEEMMMMMMMMM..NN..",
      "..NN...MMMMMMMMEEMMMMMMMM...NN..",
      "..NN...MMMMMEEELLEEEMMMMM...NN..",
      "..NN...MMMMMMELLLLEMMMMMM...NN..",
      "..NN....MMMMMMELLEMMMMMM....NN..",
      "..NNN...MMMMMELEELEMMMMM...NNN..",
      "...NNN...MMMMEEMMEEMMMM...NNN...",
      "....NNN...MMMMMMMMMMMM...NNN....",
      ".....NNN..MMMMMMMMMMMM..NNN.....",
      "......NNN..MMMMMMMMMM..NNN......",
      ".......NN...MMMMMMMM...NN.......",
      ".............MMMMMM.............",
      "..............OOOO..............",
      ".............OOOOOO.............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      ".............OOOOOO.............",
      "............OOOOOOOO............",
      "...........OOOOOOOOOO..........."
    ],
    cup_laurel: [
      "................................",
      "..........ggg......ggg..........",
      "..........ggg......ggg..........",
      ".......GGG.g........g.GGG.......",
      ".......GNNNNNNNNNNNNNNNNG.......",
      ".....g..MMMMMMMMMMMMMMMM..g.....",
      "....ggggMMMMMMMMMMMMMMMMgggg....",
      "....ggg.MMMMMMMMMMMMMMMM.ggg....",
      "........MMMMMMMMMMMMMMMM........",
      "..GGGG...MMMMMMMMMMMMMM...GGGG..",
      "..GGGG...MMMMMMMMMMMMMM...GGGG..",
      "..........MMMMMMMMMMMM..........",
      "..gg......MMMMMMMMMMMM......gg..",
      ".gggg......MMMMMMMMMM......gggg.",
      "..gg........MMMMMMMM........gg..",
      ".............MMMMMM.............",
      "..GGG.........MMMM.........GGG..",
      ".GGGG.........OOOO.........GGGG.",
      "..GG..........OOOO..........GG..",
      "..............OOOO..............",
      "...ggg........OOOO........ggg...",
      "...ggg........OOOO........ggg...",
      "..............OOOO..............",
      ".....GGG......OOOO......GGG.....",
      ".....GGG......OOOO......GGG.....",
      "........gg....OOOO....gg........",
      ".......gggg.RRRRRRRR.gggg.......",
      "........gg.GRRRRRRRRG.gg........",
      "...........GGGOOOOGGG...........",
      "..............OOOO..............",
      ".............OOOOOO.............",
      "............OOOOOOOO............",
      "...........OOOOOOOOOO..........."
    ],
    cup_grand: [
      "...............LL...............",
      "...............LL...............",
      "..............NNNN..............",
      "............NNNNNNNN............",
      "..........NNNNNNNNNNNN..........",
      ".........NNNNNNNNNNNNNN.........",
      ".......NNNNNNNNNNNNNNNNNN.......",
      ".......MMMMMMMMMMMMMMMMMM.......",
      "...NNNNNMMMMMMMMMMMMMMMMNNNNN...",
      "..NNNNNNMMMMMMMMMMMMMMMMNNNNNN..",
      "..NN...MMMMMMMMMMMMMMMMMM...NN..",
      "..NN...RRRRRRRRRRRRRRRRRR...NN..",
      "..NN...RRRRRRRRRRRRRRRRRR...NN..",
      "..NN....MMMMMMMMMMMMMMMM....NN..",
      "..NN.....MMMMMMMMMMMMMM.....NN..",
      "..NNN.....MMMMMMMMMMMM.....NNN..",
      "...NNN....MMMMMMMMMMMM....NNN...",
      "....NNN....MMMMMMMMMM....NNN....",
      ".....NNN....MMMMMMMM....NNN.....",
      "......NN.....MMMMMM.....NN......",
      "..............OOOO..............",
      ".............OOOOOO.............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      ".............OOOOOO.............",
      "............OOOOOOOO............",
      "...........OOOOOOOOOO..........."
    ],
    cup_salver: [
      "................................",
      ".............MMMMMM.............",
      "..........MMMMMMMMMMMM..........",
      ".........MMMMMMMMMMMMMM.........",
      "........MMMMMNNNNNNMMMMM........",
      ".......MMMMNNNNNNNNNNMMMM.......",
      "......MMMMNNNNNNNNNNNNMMMM......",
      ".....MMMMNNNNNNNNNNNNNNMMMM.....",
      ".....MMMNNNNNNMMMMNNNNNNMMM.....",
      ".....MMMNNNNMMMMMMMMNNNNMMM.....",
      "....MMMNNNNNMMCCCCMMNNNNNMMM....",
      "....MMMNNNNMMCCCCCCMMNNNNMMM....",
      "....MMMNNNNMMCCCCCCMMNNNNMMM....",
      "....MMMNNNNMMCCCCCCMMNNNNMMM....",
      "....MMMNNNNMMCCCCCCMMNNNNMMM....",
      "....MMMNNNNNMMCCCCMMNNNNNMMM....",
      ".....MMMNNNNMMMMMMMMNNNNMMM.....",
      ".....MMMNNNNNNMMMMNNNNNNMMM.....",
      ".....MMMMNNNNNNNNNNNNNNMMMM.....",
      "......MMMMNNNNNNNNNNNNMMMM......",
      ".......MMMMNNNNNNNNNNMMMM.......",
      "........MMMMMNNNNNNMMMMM........",
      ".........MMMMMMMMMMMMMM.........",
      "..........MMMMMMMMMMMM..........",
      ".............MMMMMM.............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      ".............OOOOOO.............",
      "............OOOOOOOO............",
      "...........OOOOOOOOOO..........."
    ],
    cup_ribbon: [
      "................................",
      "................................",
      "..........NNNNNNNNNNNN..........",
      "..........MMMMMMMMMMMM..........",
      ".......NNNNMMMMMMMMMMNNNN.......",
      "....NNNNNNNMMMMMMMMMMNNNNNNN....",
      "....NNNN..MMMMMMMMMMMM..NNNN....",
      "....NN....MMMMMMMMMMMM....NN....",
      "....NN....MMMMMMMMMMMM....NN....",
      "....NN....MMMMMMMMMMMM....NN....",
      "...RRN....MMMMMMMMMMMM....NRR...",
      "...RRN....MMMMMMMMMMMM....NRR...",
      "...RRN....MMMMMMMMMMMM....NRR...",
      "...RRNNN..MMMMMMMMMMMM..NNNRR...",
      "...RRNNNN..MMMMMMMMMM..NNNNRR...",
      "...RR..NNNNMMMMMMMMMMNNNN..RR...",
      "...RR...NNNNMMMMMMMMNNNN...RR...",
      "...RR.....NNMMMMMMMMNN.....RR...",
      "...RR.........OOOO.........RR...",
      "...RR........OOOOOO........RR...",
      "...RR.........OOOO.........RR...",
      "...RR.........OOOO.........RR...",
      "...RR.........OOOO.........RR...",
      "...R..........OOOO..........R...",
      "...R..........OOOO..........R...",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      ".............OOOOOO.............",
      "............OOOOOOOO............",
      "...........OOOOOOOOOO..........."
    ],
    cup_globe: [
      "................................",
      "................................",
      "............MMMMMMMM............",
      "...........MMMMMMMMMM...........",
      "..........MMMMMMMBBMMM..........",
      ".........MMBBBMMMMMMMMM.........",
      "........MMBBBBBMMMMMMMMM........",
      "........MMBBBBMMMMMMMMMM........",
      "........MMMBBMMMMMBBBMMM........",
      "........MMMMBMMMMMBBBBMM........",
      "........MMMMMBMMMMMBBBMM........",
      "........MMMMMBBMMMMMBMMM........",
      "........MMMMMMBMMMMBMMMM........",
      "........MMMMMMMMMMBBMMMM........",
      ".........MMMMMMMMMMMMMM.........",
      "..........MMMMMMMMMMMM..........",
      "...........MMMMMMMMMM...........",
      "............MMMMMMMM............",
      "................................",
      "...........NNNNNNNNNN...........",
      "............NNNNNNNN............",
      ".............OOOOOO.............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      "..............OOOO..............",
      ".............OOOOOO.............",
      "............OOOOOOOO............",
      "...........OOOOOOOOOO..........."
    ]
  };
  function isAwardStyle(style) {
    return Object.prototype.hasOwnProperty.call(AWARD_MAPS, style);
  }
  var colCache = /* @__PURE__ */ new Map();
  var hex2 = (n) => Math.max(0, Math.min(255, Math.round(n))).toString(16).padStart(2, "0");
  var ch = (c, i) => parseInt(c.substr(i, 2), 16);
  function shade(c, f) {
    const k = c + "*" + f;
    let v = colCache.get(k);
    if (v) return v;
    v = "#" + [1, 3, 5].map((i) => hex2(ch(c, i) * f)).join("");
    colCache.set(k, v);
    return v;
  }
  function mix(a, b, t) {
    const k = a + b + t;
    let v = colCache.get(k);
    if (v) return v;
    v = "#" + [1, 3, 5].map((i) => Math.round(ch(a, i) * (1 - t) + ch(b, i) * t).toString(16).padStart(2, "0")).join("");
    colCache.set(k, v);
    return v;
  }
  function profile(style) {
    const rows = [], hs = [];
    let emblem = null, rib = null;
    const a = (part, n, w0, w1 = w0, ease) => {
      for (let i = 0; i < n; i++) {
        const t = n === 1 ? 0 : i / (n - 1), e = ease === "in" ? t * t : ease === "out" ? 1 - (1 - t) * (1 - t) : t;
        rows.push({ part, hw: Math.round(w0 + (w1 - w0) * e) });
      }
    };
    switch (style) {
      case "classic":
        a("rim", 1, 11);
        a("lip", 1, 11);
        a("bowl", 7, 11);
        a("bowl", 9, 11, 5, "in");
        a("bowl", 2, 4, 3);
        a("stem", 2, 2);
        a("knot", 2, 3);
        a("stem", 7, 2);
        a("foot", 1, 4);
        a("foot", 1, 6);
        hs.push([[10, 1], [12, 1], [13, 2], [13, 9], [12, 11], [7, 13]]);
        emblem = 7;
        rib = [13, 5];
        break;
      case "goblet":
        a("rim", 1, 10);
        a("lip", 1, 10);
        a("bowl", 7, 10);
        a("bowl", 8, 10, 4, "in");
        a("bowl", 1, 3);
        a("stem", 2, 2);
        a("knot", 2, 3);
        a("stem", 8, 2);
        a("foot", 1, 4);
        a("foot", 2, 5, 7, "out");
        hs.push([[9, 1], [11, 1], [12, 2], [12, 7], [11, 9], [5, 11]]);
        rib = [12, 3];
        break;
      case "loving":
        a("rim", 1, 10);
        a("lip", 1, 10);
        a("bowl", 7, 10);
        a("bowl", 9, 10, 4, "in");
        a("stem", 9, 2);
        a("foot", 1, 4);
        a("foot", 5, 5, 8, "out");
        hs.push([[9, 2], [12, 2], [14, 4], [14, 8], [12, 10], [6, 11]]);
        rib = [14, 5];
        break;
      case "urn":
        a("finial", 2, 1);
        a("finial", 1, 2);
        a("lid", 1, 3);
        a("lid", 2, 5, 6);
        a("rim", 1, 8);
        a("lip", 1, 7);
        a("band", 1, 7);
        a("bowl", 4, 7, 9, "out");
        a("bowl", 7, 9);
        a("bowl", 5, 9, 4, "in");
        a("stem", 5, 2);
        a("foot", 1, 4);
        a("foot", 2, 5, 6);
        break;
      case "chalice":
        a("rim", 1, 11);
        a("lip", 1, 11);
        a("bowl", 14, 11, 3);
        a("bowl", 1, 2);
        a("stem", 3, 1);
        a("knot", 2, 2);
        a("stem", 8, 1);
        a("foot", 1, 3);
        a("foot", 2, 4, 6);
        break;
      case "tall":
        a("rim", 1, 8);
        a("lip", 1, 8);
        a("bowl", 9, 8, 6);
        a("bowl", 4, 6, 3);
        a("knot", 1, 2);
        a("stem", 2, 1);
        a("band", 2, 3);
        a("stem", 10, 1);
        a("foot", 1, 3);
        a("foot", 2, 4, 6);
        break;
      case "winged":
        a("rim", 1, 10);
        a("lip", 1, 10);
        a("bowl", 6, 10);
        a("bowl", 8, 10, 3, "in");
        a("stem", 3, 1);
        a("knot", 2, 2);
        a("stem", 9, 1);
        a("foot", 1, 3);
        a("foot", 2, 5, 6);
        hs.push([[9, 0], [12, 0], [14, 1], [14, 4], [13, 7], [7, 9]]);
        rib = [14, 2];
        break;
      case "league":
        a("rim", 1, 9);
        a("lip", 1, 9);
        a("bowl", 11, 9, 8);
        a("bowl", 6, 8, 3, "in");
        a("stem", 2, 2);
        a("knot", 2, 3);
        a("stem", 7, 2);
        a("foot", 1, 4);
        a("foot", 2, 5, 6);
        hs.push([[8, 1], [10, 1], [11, 2], [11, 8]]);
        rib = [11, 8];
        break;
      case "ball":
        a("ball", 1, 3);
        a("ball", 1, 5);
        a("ball", 1, 6);
        a("ball", 5, 7);
        a("ball", 1, 6);
        a("ball", 1, 5);
        a("ball", 1, 3);
        a("band", 1, 2);
        a("stem", 1, 1);
        a("stem", 6, 2);
        a("knot", 2, 3);
        a("stem", 8, 2);
        a("band", 1, 3);
        a("foot", 1, 4);
        a("foot", 2, 5, 6);
        break;
      case "bowl":
        a("rim", 1, 14);
        a("lip", 1, 14);
        a("bowl", 4, 13);
        a("bowl", 9, 13, 3, "in");
        a("stem", 3, 2);
        a("knot", 2, 3);
        a("stem", 10, 2);
        a("foot", 1, 4);
        a("foot", 2, 5, 6);
        break;
      default:
        a("void", AWARD_MAP_ROWS, 0);
        break;
    }
    a("ptop", 1, 9);
    a("plinth", 5, 9);
    a("pbase", 1, 10);
    return { rows, hs, emblem, rib };
  }
  function ramp(k, w) {
    if (w <= 2) return k === 0 ? 1 : 3;
    if (w <= 4) return [1, 0, 2, 3][k];
    const t = (k + 0.5) / w;
    return t < 0.1 ? 2 : t < 0.2 ? 1 : t < 0.32 ? 0 : t < 0.58 ? 1 : t < 0.76 ? 2 : t < 0.9 ? 3 : 4;
  }
  function buildTrophyGrid(input, opts = {}) {
    var _a, _b;
    const c = __spreadValues(__spreadValues({}, DEFAULT_TROPHY_CONFIG), input);
    const shadow = !!opts.shadow, outline = (_a = opts.outline) != null ? _a : false, cx = CX;
    const g = Array.from({ length: H }, () => Array(W).fill(null));
    const pt = Array.from({ length: H }, () => Array(W).fill(null));
    const inb = (x, y) => x >= 0 && y >= 0 && x < W && y < H;
    const put = (x, y, v, p) => {
      if (inb(x, y)) {
        g[y][x] = v;
        pt[y][x] = p;
      }
    };
    const { rows, hs, emblem, rib } = profile(c.style);
    const n = rows.length, y0 = BASE + 1 - n;
    const pal = (part) => METALS[c.finish === "silver" ? "silver" : c.finish === "bronze" ? "bronze" : c.finish === "gold" ? "gold" : GOLD_PARTS.has(part) ? "gold" : "silver"];
    const awardMap = isAwardStyle(c.style) ? AWARD_MAPS[c.style] : null;
    const clamp = (v) => Math.max(0, Math.min(5, v));
    if (shadow) {
      const hw = rows[n - 1].hw, sh = "rgba(0,0,0,.18)";
      for (let x = cx - hw - 2; x < cx + hw + 2; x++) put(x, BASE + 1, sh, "shadow");
      for (let x = cx - hw; x < cx + hw; x++) put(x, BASE + 2, sh, "shadow");
    }
    for (const poly of hs) for (let k = 0; k < poly.length - 1; k++) {
      const [d0, r0] = poly[k], [d1, r1] = poly[k + 1], steps = Math.max(Math.abs(d1 - d0), Math.abs(r1 - r0), 1);
      for (let s = 0; s <= steps; s++) {
        const d = Math.round(d0 + (d1 - d0) * s / steps), rr = Math.round(r0 + (r1 - r0) * s / steps);
        for (const dd of [d, d + 1]) for (const yy of [rr, rr + 1]) {
          put(cx - 1 - dd, y0 + yy, "#000", "handleL");
          put(cx + dd, y0 + yy, "#000", "handleR");
        }
      }
    }
    const start = [], end = [];
    for (let i = 0; i < n; i++) start[i] = i > 0 && rows[i - 1].part === rows[i].part ? start[i - 1] : i;
    for (let i = n - 1; i >= 0; i--) end[i] = i < n - 1 && rows[i + 1].part === rows[i].part ? end[i + 1] : i;
    for (let i = 0; i < n; i++) {
      const { part, hw } = rows[i], w = hw * 2, y = y0 + i, prev = i > 0 ? rows[i - 1] : null, pHw = prev ? prev.hw : 0;
      if (WOODP.has(part)) {
        for (let k = 0; k < w; k++) {
          const x = cx - hw + k, off = x - cx, d = off < 0 ? -off - 1 : off, t = (k + 0.5) / w;
          let tone = t < 0.08 ? 0 : t < 0.74 ? 1 : t < 0.9 ? 2 : 3;
          if (part === "ptop") tone = prev && !WOODP.has(prev.part) && d < pHw ? 2 : t < 0.8 ? 0 : 1;
          else if (part === "pbase" || i === end[i]) tone = Math.min(4, tone + 1);
          put(x, y, WOOD[tone], part);
        }
        continue;
      }
      const P = pal(part);
      let shift = 0;
      if (part === "rim" || part === "band" || part === "frim") shift -= 1;
      if (part === "lip") shift += 1;
      if (part === "bowl" && end[i] - i < 2) shift += 1;
      if (part === "ball") {
        if (i - start[i] < 2) shift -= 1;
        if (end[i] - i < 2) shift += 1;
      }
      if (prev && prev.part !== part && pHw >= hw + 2) shift += 1;
      let glint = part === "rim";
      for (let k = 0; k < w; k++) {
        const x = cx - hw + k, off = x - cx, d = off < 0 ? -off - 1 : off, base = ramp(k, w);
        let tone = base + shift;
        if (!prev || d >= pHw) tone -= 1;
        let v = P[clamp(tone)];
        if (glint && base === 0) {
          v = "#ffffff";
          glint = false;
        }
        put(x, y, v, part);
      }
    }
    if (awardMap) {
      const at = (x, y) => y >= 0 && y < awardMap.length && x >= 0 && x < W ? awardMap[y][x] : ".";
      for (let y = 0; y < awardMap.length; y++) for (let x = 0; x < W; x++) {
        const k = awardMap[y][x];
        if (k === ".") continue;
        let l = x;
        while (l > 0 && awardMap[y][l - 1] === k) l--;
        let r = x;
        while (r < W - 1 && awardMap[y][r + 1] === k) r++;
        const runW = r - l + 1, top = at(x, y - 1) !== k, bottom = at(x, y + 1) !== k;
        const P = pal(k === "N" || k === "O" ? "stem" : "rim");
        let v;
        if (k === "M" || k === "N" || k === "O") {
          const tt = (x - l + 0.5) / runW;
          let tone = runW <= 2 ? tt < 0.5 ? 1 : 3 : tt < 0.12 ? 2 : tt < 0.25 ? 1 : tt < 0.38 ? 0 : tt < 0.6 ? 1 : tt < 0.78 ? 2 : tt < 0.92 ? 3 : 4;
          if (top) tone -= 1;
          if (bottom) tone += 1;
          v = P[clamp(tone)];
        } else if (k === "E") v = P[4];
        else if (k === "L") v = P[0];
        else {
          const base = (_b = AWARD_FLAT[k]) != null ? _b : AWARD_FLAT.D;
          v = l === x || top ? mix(base, "#ffffff", 0.15) : r === x || bottom ? shade(base, 0.78) : base;
        }
        put(x, y0 + y, v, "award");
      }
    }
    for (let i = 0; i < n; i++) if (rows[i].part === "plinth" && start[i] === i) {
      const L = end[i] - i + 1;
      if (L < 3) continue;
      const ph = L >= 5 ? 3 : 2, ps = i + Math.floor((L - ph) / 2), hwP = Math.min(5, rows[i].hw - 2), P = pal("plaque");
      for (let j = 0; j < ph; j++) for (let k = 0; k < hwP * 2; k++) {
        let tone = j === 0 ? ph === 3 ? 0 : 1 : j === ph - 1 ? 3 : 1;
        if (ph === 3 && j === 1 && k > 0 && k < hwP * 2 - 1 && k % 2 === 0) tone = 3;
        if (k === hwP * 2 - 1) tone += 1;
        put(cx - hwP + k, y0 + ps + j, P[clamp(tone)], "plaque");
      }
    }
    if (emblem !== null) {
      const P = pal("emblem"), ey = y0 + emblem + 0.5;
      for (let y = Math.floor(ey) - 3; y <= Math.floor(ey) + 3; y++) for (let x = cx - 4; x < cx + 4; x++) {
        if (!inb(x, y) || pt[y][x] !== "bowl") continue;
        const dist = Math.hypot(x + 0.5 - cx, y + 0.5 - ey);
        if (dist < 1.6) put(x, y, P[x < cx && y < ey ? 0 : 1], "emblem");
        else if (dist < 2.7) put(x, y, P[3], "emblem");
      }
    }
    const bi = rows.findIndex((r) => r.part === "ball");
    if (bi >= 0) {
      const P = pal("ball"), by = y0 + bi;
      const panels = [[cx - 1, by + 4], [cx, by + 4], [cx - 1, by + 5], [cx, by + 5], [cx - 2, by + 5], [cx + 1, by + 4], [cx - 5, by + 3], [cx - 5, by + 4], [cx + 4, by + 6], [cx + 4, by + 7], [cx - 3, by + 8], [cx + 1, by + 1], [cx + 2, by + 1]];
      for (const [x, y] of panels) if (inb(x, y) && pt[y][x] === "ball") put(x, y, P[3], "ball");
    }
    const occ = (x, y) => inb(x, y) && !!pt[y][x] && pt[y][x] !== "shadow";
    const HP = pal("handle");
    for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) {
      const p = pt[y][x];
      if (p !== "handleL" && p !== "handleR") continue;
      let tone = p === "handleL" ? 1 : 3;
      if (!occ(x, y - 1)) tone -= 1;
      else if (!occ(x, y + 1)) tone += 1;
      g[y][x] = HP[clamp(tone)];
    }
    if (c.ribbons && !awardMap) {
      const RP = c.ribbonPrimary || "#c8202f", RS = c.ribbonSecondary || "#f4f3ee", mir = (x) => 2 * cx - 1 - x;
      const tail = (x0, ty, len, v, part, sway, mirror) => {
        for (let j = 0; j < len; j++) {
          const sx = x0 + (j >= Math.floor(len / 2) ? sway : 0);
          for (let k = 0; k < 3; k++) {
            if (j === len - 1 && k === 1) continue;
            put(sx + k, ty + j, v, part);
            if (mirror) put(mir(sx + k), ty + j, v, part);
          }
        }
      };
      if (rib) {
        const [d, row] = rib, x0 = cx - 1 - (d + 1), ky = y0 + row;
        tail(x0 + 2, ky + 2, 8, RS, "ribS", 1, true);
        tail(x0, ky + 1, 10, RP, "ribP", 0, true);
        for (let k = 0; k < 3; k++) for (let j = 0; j < 2; j++) {
          put(x0 + k, ky + j, RP, "ribK");
          put(mir(x0 + k), ky + j, RP, "ribK");
        }
      } else {
        const si = rows.findIndex((r) => r.part === "stem"), ky = y0 + (si < 0 ? Math.floor(n / 2) : si);
        const pi = rows.findIndex((r) => WOODP.has(r.part)), room = (pi < 0 ? BASE + 1 : y0 + pi) - 1 - (ky + 2);
        const lenP = Math.max(3, Math.min(8, room)), lenS = Math.max(3, Math.min(7, room - 1));
        tail(cx - 3, ky + 2, lenP, RP, "ribP", -1, false);
        tail(cx, ky + 2, lenS, RS, "ribS", 1, false);
        for (let j = -1; j <= 1; j++) for (let k = 0; k < 3; k++) {
          put(cx - 5 + k, ky + j, RP, "ribK");
          put(cx + 2 + k, ky + j, RP, "ribK");
        }
        for (let j = 0; j < 2; j++) for (let k = 0; k < 2; k++) put(cx - 1 + k, ky + j, RS, "ribC");
      }
      const isR = (q) => q === "ribP" || q === "ribS" || q === "ribK" || q === "ribC";
      for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) {
        const q = pt[y][x];
        if (!isR(q)) continue;
        const v = g[y][x], l = x > 0 ? pt[y][x - 1] : null, r = x < W - 1 ? pt[y][x + 1] : null, dn = y < H - 1 ? pt[y + 1][x] : null;
        let o = v;
        if (q === "ribK") o = l !== q ? mix(v, "#ffffff", 0.2) : dn !== q ? shade(v, 0.7) : shade(v, 0.86);
        else if (l !== q) o = mix(v, "#ffffff", 0.25);
        else if (r !== q) o = shade(v, 0.74);
        else if (y % 4 === 0) o = shade(v, 0.9);
        g[y][x] = o;
      }
    }
    const PW = W + 2, PH = H + 2;
    const pad = Array.from({ length: PH }, () => Array(PW).fill(null));
    for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) pad[y + 1][x + 1] = g[y][x];
    if (outline) {
      const solid = (x, y) => {
        const v = x >= 0 && y >= 0 && x < PW && y < PH ? pad[y][x] : null;
        return !!v && v[0] === "#";
      };
      const add = [];
      for (let y = 0; y < PH; y++) for (let x = 0; x < PW; x++) {
        const v = pad[y][x];
        if ((v === null || v[0] !== "#") && (solid(x - 1, y) || solid(x + 1, y) || solid(x, y - 1) || solid(x, y + 1))) add.push([x, y]);
      }
      add.forEach(([x, y]) => {
        pad[y][x] = OUTLINE;
      });
    }
    return pad;
  }
  var SEAM = 0.04;
  function toImage(grid) {
    const h = grid.length, w = grid[0].length, byColor = /* @__PURE__ */ new Map();
    for (let y = 0; y < h; y++) {
      const row = grid[y];
      let x = 0;
      while (x < w) {
        const c = row[x];
        if (!c) {
          x++;
          continue;
        }
        let e = x + 1;
        while (e < w && row[e] === c) e++;
        const rw = e - x + SEAM;
        let list = byColor.get(c);
        if (!list) {
          list = [];
          byColor.set(c, list);
        }
        list.push(`M${x} ${y}h${rw}v${1 + SEAM}h${-rw}z`);
        x = e;
      }
    }
    return { width: w, height: h, paths: Array.from(byColor, ([color, parts]) => ({ color, d: parts.join("") })) };
  }
  function renderTrophy(config, opts = {}) {
    return toImage(buildTrophyGrid(config, opts));
  }

  // scripts/trophy-compositor/entry.ts
  function composeTrophySvg(config, scale = 4, opts = {}) {
    var _a, _b, _c, _d, _e;
    const background = (_a = opts.background) != null ? _a : "none";
    const onColour = background === "colour";
    const image = renderTrophy(config != null ? config : {}, {
      shadow: (_b = opts.shadow) != null ? _b : onColour,
      outline: (_c = opts.outline) != null ? _c : false
    });
    const pad = Math.max(0, Math.round((_d = opts.padding) != null ? _d : 0));
    const w = image.width + pad * 2;
    const h = image.height + pad * 2;
    const bg = onColour ? `<rect x="0" y="0" width="${w}" height="${h}" fill="${(_e = opts.backgroundColor) != null ? _e : TROPHY_BG}"></rect>` : "";
    const paths = image.paths.map((p) => `<path d="${p.d}" fill="${p.color}"></path>`).join("");
    const content = pad > 0 ? `<g transform="translate(${pad} ${pad})">${paths}</g>` : paths;
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${w} ${h}" width="${w * scale}" height="${h * scale}">${bg}${content}</svg>`;
  }
  function randomTrophyConfig() {
    const pick = (xs) => xs[Math.floor(Math.random() * xs.length)];
    const ribbonPrimary = pick(KIT_COLORS);
    let ribbonSecondary = ribbonPrimary;
    while (ribbonSecondary === ribbonPrimary && KIT_COLORS.length > 1) {
      ribbonSecondary = pick(KIT_COLORS);
    }
    return {
      style: pick(TROPHY_STYLES).id,
      finish: pick(TROPHY_FINISHES).id,
      ribbons: Math.random() < 0.6,
      ribbonPrimary,
      ribbonSecondary
    };
  }
  window.composeTrophySvg = composeTrophySvg;
  window.randomTrophyConfig = randomTrophyConfig;
  window.TROPHY_SPRITE_OPTIONS = { TROPHY_STYLES, TROPHY_FINISHES, KIT_COLORS };
  window.DEFAULT_TROPHY_CONFIG = DEFAULT_TROPHY_CONFIG;
  window.TROPHY_BG = TROPHY_BG;
  window.TROPHY_SPRITE_SIZE = { width: TROPHY_WIDTH, height: TROPHY_HEIGHT };
})();
