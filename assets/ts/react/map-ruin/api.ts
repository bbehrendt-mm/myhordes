import {TranslationStrings} from "./strings";
import {TranslatableAPI} from "../index";

export type Decal = {
    i: string;
    h: number,
    w: number,
    x: number,
    y: number,
}

export type AssetResponse = {
    tiles: {
        exit: string;
        room: string;
        '1' : string;
        '2' : string;
        '3' : string;
        '4' : string;
        '5' : string;
        '6' : string;
        '7' : string;
        '8' : string;
        '9' : string;
        '10': string;
        '11': string;
        '12': string;
        '13': string;
        '14': string;
        '15': string;
    },
    doors: {
        open_up: {
            [key: number]: Decal;
        };
        open_down: {
            [key: number]: Decal;
        };
        open: {
            [key: number]: Decal;
        };
        closed: {
            [key: number]: Decal;
        };
    },
    decals: { [key: string]: Decal },
    actors: {
        player: string,
        zombie: string,
        zombie_local: string,
        player_noox: string,
        zombie_dead: string,
        zombie_dead_local: string,
    }
    fog: [string,string],
    ui: {
        oxygen: string,
        frame: string,
        scanner: string,
        arrow_0: string,
        arrow_1: string,
        arrow_2: string,
        suggest: string,
    }
};

export type MovementControls = {
    e?: boolean,
    w?: boolean,
    s?: boolean,
    n?: boolean,
}

export type ZombieCount = {
    active: number,
    killed: number
}

export type ExplorationStatus = {
    rid: string
    paused: boolean,
    grace: number,
    exit: number,
    shifted: boolean | null,
    activity: number,
    floor: number,
    zombies: ZombieCount,
    timeout: number,
    move: MovementControls|null,
    corridors: MovementControls,
}

export type ExplorationTileset = {
    tile: number | null,
    door: {
        t: number,
        o: boolean,
        l: number
    } | null,
    deco: number | null,
}

export type ZoneResponse = {
    status: ExplorationStatus;
    tileset: ExplorationTileset;
}


export class RuinExplorationAPI extends TranslatableAPI<TranslationStrings> {

    constructor() { super('game/beyond/e-ruin') }

    public assets(theme: string): Promise<AssetResponse> {
        return this.fetch.from(`/assets/${theme}`)
            .request().get() as Promise<AssetResponse>;
    }

    public zone(silent: boolean = false): Promise<ZoneResponse> {
        return this.fetch.from(`/explore`)
            .withErrorMessages(!silent)
            .request().get() as Promise<ZoneResponse>;
    }

    public move(from: string, dx: number, dy: number, dz: number = 0): Promise<ZoneResponse> {
        return this.fetch.from(`/explore`)
            .request().patch({from,dx,dy,dz}) as Promise<ZoneResponse>;
    }

    public shift(from: string, shift: boolean): Promise<ZoneResponse> {
        return this.fetch.from(`/explore`)
            .request().patch({from, shift: shift ? 1 : -1}) as Promise<ZoneResponse>;
    }
}
